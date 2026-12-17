<?php

namespace App\Actions;

use App\Exceptions\InvalidProfilePayload;
use App\Models\Profile;
use App\Models\ProfileRefreshLog;
use App\Services\Profiles\ParsedProfile;
use App\Services\Profiles\ProfilePayloadParser;
use App\Services\Profiles\UpstreamResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The fixed handler.
 *
 *   - Only a 2xx response with a valid body can change data.
 *   - Reads likes from the old and new formats; a missing value is an error, never 0.
 *   - Writes only if the response revision is newer than the stored one (out-of-order safe).
 *   - Running the same response twice changes nothing the second time (safe on redelivery).
 *   - last_synced_at moves only when data is confirmed; last_attempted_at moves every time.
 *   - Every attempt gets a log row with its real outcome.
 */
final class RefreshProfileAction implements RefreshesProfile
{
    public function __construct(private readonly ProfilePayloadParser $parser) {}

    public function execute(Profile $profile, UpstreamResponse $response, array $context = []): string
    {
        if (! $response->successful()) {
            return $this->recordFailure($profile, $response, $context, $this->failureOutcome($response), $this->failureMessage($response));
        }

        try {
            $parsed = $this->parser->parse($response->body);
        } catch (InvalidProfilePayload $e) {
            return $this->recordFailure($profile, $response, $context, ProfileRefreshLog::INVALID, $e->getMessage());
        }

        // Compare-and-set instead of a locking transaction:
        //   read the row, decide, then write with a WHERE that only matches if the row still has
        //   the likes and revision we decided on. If another worker wrote in between, the UPDATE
        //   matches 0 rows and we decide again on fresh data.
        // One statement is atomic on every database, holds no lock while PHP runs, and can't hit
        // SQLite's "database is locked" read-to-write upgrade failure.
        for ($try = 1; $try <= 3; $try++) {
            /** @var Profile $stored */
            $stored = Profile::query()->findOrFail($profile->id);

            [$outcome, $message] = $this->decide($stored, $parsed);

            $now = now();
            $changes = [
                'last_attempted_at' => $now,
                'last_outcome' => $outcome,
                'updated_at' => $now,
            ];

            if ($outcome === ProfileRefreshLog::UPDATED) {
                $changes += [
                    'likes' => $parsed->likes,
                    'revision' => $parsed->revision ?? $stored->revision,
                    'name' => $parsed->name ?? $stored->name,
                    'onlyfans_id' => $parsed->onlyfansId ?? $stored->onlyfans_id,
                    'raw_payload' => json_encode($parsed->raw),
                ];
            }

            if (in_array($outcome, ProfileRefreshLog::CONFIRMED, true)) {
                $changes += [
                    'last_synced_at' => $now,
                    'last_error' => null,
                    'consecutive_failures' => 0,
                    'next_refresh_at' => $now->copy()->addMinutes(config('fansapi.refresh.interval_minutes')),
                ];
            } else {
                $changes['last_error'] = $message;
            }

            $guarded = Profile::query()->whereKey($stored->id);
            $stored->revision === null ? $guarded->whereNull('revision') : $guarded->where('revision', $stored->revision);
            $stored->likes === null ? $guarded->whereNull('likes') : $guarded->where('likes', $stored->likes);

            if ($guarded->update($changes) === 1) {
                $profile->setRawAttributes(Profile::query()->findOrFail($profile->id)->getAttributes(), true);
                $this->log($profile, $response, $context, $outcome, $message, $parsed);

                return $outcome;
            }

            Log::info('profile.refresh.cas_retry', ['username' => $stored->username, 'try' => $try]);
        }

        // The row kept changing under us. Write nothing; the next refresh will try again.
        return $this->recordFailure($profile, $response, $context, ProfileRefreshLog::CONFLICT, 'Row changed by another worker three times in a row; nothing written.');
    }

    /** Called by the job when it runs out of retries. Data is kept; the profile is marked as failing. */
    public function markGaveUp(Profile $profile, UpstreamResponse $last, array $context = []): string
    {
        return $this->recordFailure(
            $profile,
            $last,
            $context,
            ProfileRefreshLog::GAVE_UP,
            'Retries used up after '.($context['attempt'] ?? '?').' attempts; last: '.$this->failureMessage($last),
        );
    }

    /** @return array{0:string, 1:?string} */
    private function decide(Profile $stored, ParsedProfile $parsed): array
    {
        // Brand-new profile, or upstream without revisions (live API): accept any valid value.
        if ($stored->revision === null || $parsed->revision === null) {
            return $stored->likes === $parsed->likes && $stored->likes !== null
                ? [ProfileRefreshLog::UNCHANGED, null]
                : [ProfileRefreshLog::UPDATED, null];
        }

        if ($parsed->revision < $stored->revision) {
            return [ProfileRefreshLog::STALE, "Revision {$parsed->revision} is older than stored {$stored->revision}."];
        }

        if ($parsed->revision === $stored->revision) {
            return $parsed->likes === $stored->likes
                ? [ProfileRefreshLog::UNCHANGED, null]
                : [ProfileRefreshLog::CONFLICT, "Revision {$parsed->revision} already stored with likes {$stored->likes}, response says {$parsed->likes}."];
        }

        return [ProfileRefreshLog::UPDATED, null];
    }

    private function recordFailure(Profile $profile, UpstreamResponse $response, array $context, string $outcome, string $message): string
    {
        // Only bookkeeping columns change. likes, revision and last_synced_at stay as they were.
        Profile::query()->whereKey($profile->id)->update([
            'last_attempted_at' => now(),
            'last_outcome' => $outcome,
            'last_error' => $message,
            'consecutive_failures' => DB::raw('consecutive_failures + 1'),
            'updated_at' => now(),
        ]);
        $profile->refresh();

        $this->log($profile, $response, $context, $outcome, $message);

        return $outcome;
    }

    private function failureOutcome(UpstreamResponse $response): string
    {
        return match (true) {
            $response->rateLimited() => ProfileRefreshLog::RATE_LIMITED,
            $response->notFound() => ProfileRefreshLog::NOT_FOUND,
            default => ProfileRefreshLog::UPSTREAM_ERROR,
        };
    }

    private function failureMessage(UpstreamResponse $response): string
    {
        if ($response->status === 0) {
            return 'Network error: '.($response->error ?? 'unknown');
        }

        $body = $response->body === null ? 'empty body' : 'body present';

        return "HTTP {$response->status}, {$body}".($response->rateLimited() && $response->retryAfter() === null ? ', no Retry-After' : '');
    }

    private function log(Profile $profile, UpstreamResponse $response, array $context, string $outcome, ?string $message, ?ParsedProfile $parsed = null): void
    {
        $row = [
            'profile_id' => $profile->id,
            'account' => $profile->account,
            'handler' => $context['handler'] ?? 'fixed',
            'outcome' => $outcome,
            'http_status' => $response->status,
            'response_revision' => $parsed?->revision,
            'response_likes' => $parsed?->likes,
            'stored_likes' => $profile->likes,
            'stored_revision' => $profile->revision,
            'attempt' => $context['attempt'] ?? 1,
            'queue_wait_ms' => $context['queue_wait_ms'] ?? null,
            'duration_ms' => $context['duration_ms'] ?? null,
            'run_id' => $context['run_id'] ?? null,
            'message' => $message,
        ];

        ProfileRefreshLog::create($row);

        $level = in_array($outcome, ProfileRefreshLog::CONFIRMED, true) || $outcome === ProfileRefreshLog::STALE ? 'info' : 'warning';
        Log::log($level, 'profile.refresh', ['username' => $profile->username] + $row);
    }
}