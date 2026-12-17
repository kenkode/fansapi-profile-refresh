<?php

namespace App\Jobs;

use App\Actions\LegacyRefreshProfileAction;
use App\Models\Profile;
use App\Services\Profiles\ProfileSource;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * THE BROKEN JOB, kept to reproduce the incident.
 * No per-account limit, no dedupe, no retry: every job "completes" even when upstream failed,
 * and the busy account's slow jobs sit in the same FIFO queue as everyone else's.
 */
class LegacyRefreshProfileJob implements ShouldQueue
{
    use Queueable;

    public float $dispatchedAt;

    public function __construct(
        public readonly int $profileId,
        public readonly string $account = 'default',
        public readonly ?string $runId = null,
    ) {
        $this->dispatchedAt = microtime(true);
        $this->onQueue(config('fansapi.refresh.queue'));
    }

    public function handle(ProfileSource $source, LegacyRefreshProfileAction $action): void
    {
        $profile = Profile::find($this->profileId);

        if ($profile === null) {
            return;
        }

        $started = microtime(true);
        $response = $source->fetch($profile->username, $profile->account);

        $action->execute($profile, $response, [
            'handler' => 'legacy',
            'run_id' => $this->runId,
            'attempt' => $this->attempts(),
            'queue_wait_ms' => (int) round(($started - $this->dispatchedAt) * 1000),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);
    }

    public function tags(): array
    {
        return ['legacy', 'profile:'.$this->profileId, 'account:'.$this->account];
    }
}
