<?php

namespace App\Jobs;

use App\Actions\RefreshProfileAction;
use App\Models\Profile;
use App\Models\ProfileRefreshLog;
use App\Services\Profiles\ProfileSource;
use App\Services\Profiles\UpstreamResponse;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Refreshes one profile. The fixed version.
 *
 * Why the queue stops starving:
 *   - No sleeping inside a worker. A 429 or 500 releases the job back to the queue with a
 *     randomized delay, so the worker is free at once for other accounts.
 *   - Per-account concurrency limit (Redis funnel). A busy account can hold at most N workers;
 *     its extra jobs are released for a few seconds instead of blocking the queue.
 *   - One queued refresh per profile (ShouldBeUnique), so a busy account can't pile up duplicates.
 *
 * The job carries only IDs, never the model or the payload: small Redis payloads, low worker RAM.
 */
class RefreshProfileJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    /**
     * 0 = no Laravel-level cap. Releases for fairness are not failures, so we count real
     * upstream attempts ourselves (upstreamAttempt) and give up after fansapi.refresh.max_attempts.
     */
    public int $tries = 0;

    public int $timeout = 30;

    public int $uniqueFor = 900;

    public float $dispatchedAt;

    public function __construct(
        public readonly int $profileId,
        public readonly string $account = 'default',
        public readonly ?string $runId = null,
    ) {
        $this->dispatchedAt = microtime(true);
        $this->onQueue(config('fansapi.refresh.queue'));
    }

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    public function handle(ProfileSource $source, RefreshProfileAction $action): void
    {
        $fair = config('fansapi.fairness');

        if (! $fair['enabled']) {
            $this->refresh($source, $action);

            return;
        }

        Redis::funnel('fansapi:account:'.$this->account)
            ->limit($fair['per_account_concurrency'])
            ->releaseAfter($fair['lock_seconds'])
            ->block(0)
            ->then(
                fn () => $this->refresh($source, $action),
                // This account already has its share of workers. Step aside; other accounts go first.
                fn () => $this->release(random_int(1, 3)),
            );
    }

    public function refresh(ProfileSource $source, RefreshProfileAction $action): void
    {
        $profile = Profile::find($this->profileId);

        if ($profile === null) {
            return;
        }

        $attempt = $this->upstreamAttempt();
        $started = microtime(true);
        $response = $source->fetch($profile->username, $profile->account);

        $context = [
            'handler' => 'fixed',
            'run_id' => $this->runId,
            'attempt' => $attempt,
            'queue_wait_ms' => $this->queueWaitMs($started),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ];

        $outcome = $action->execute($profile, $response, $context);

        if (! in_array($outcome, ProfileRefreshLog::RETRYABLE, true)) {
            $this->forgetAttempts();

            return;
        }

        if ($attempt >= config('fansapi.refresh.max_attempts')) {
            $action->markGaveUp($profile, $response, $context);
            $this->forgetAttempts();

            return;
        }

        $delay = $this->retryDelay($response, $attempt);

        Log::info('profile.refresh.retry', [
            'username' => $profile->username,
            'account' => $profile->account,
            'outcome' => $outcome,
            'attempt' => $attempt,
            'delay_s' => $delay,
        ]);

        $this->release($delay);
    }

    /**
     * Retry-After if upstream sent one (plus a little jitter), otherwise "full jitter":
     * a random delay between 1 and min(cap, base * 2^attempt) seconds, so retries don't
     * all hit upstream at the same moment.
     */
    public function retryDelay(UpstreamResponse $response, int $attempt = 1): int
    {
        $retryAfter = $response->retryAfter();

        if ($retryAfter !== null) {
            return $retryAfter + random_int(0, 3);
        }

        $cfg = config('fansapi.refresh');
        $ceiling = (int) min($cfg['retry_cap_seconds'], $cfg['retry_base_seconds'] * (2 ** max(1, $attempt)));

        return random_int(1, max(1, $ceiling));
    }

    /** Counts calls to upstream for this queued job. Survives release() because the job UUID stays the same. */
    private function upstreamAttempt(): int
    {
        $key = $this->attemptsKey();
        Cache::add($key, 0, 3600);

        return (int) Cache::increment($key);
    }

    private function forgetAttempts(): void
    {
        Cache::forget($this->attemptsKey());
    }

    private function attemptsKey(): string
    {
        try {
            $id = $this->job?->uuid();
        } catch (\Throwable) {
            $id = null;   // fake queue job in tests has no payload
        }

        $id = $id ?: 'profile-'.$this->profileId;

        return 'profile-refresh-attempts:'.$id;
    }

    private function queueWaitMs(float $started): int
    {
        // For a released job this includes the retry delay. That's intended: it's how long the refresh really waited.
        return max(0, (int) round(($started - $this->dispatchedAt) * 1000));
    }

    public function tags(): array
    {
        return ['profile:'.$this->profileId, 'account:'.$this->account];
    }
}
