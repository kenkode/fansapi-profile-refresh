<?php

namespace App\Console\Commands;

use App\Jobs\LegacyRefreshProfileJob;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\Profiles\SimulatedProfileSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/**
 * Repeatable workload against the simulated upstream.
 *
 * One busy account with many profiles and many refresh requests is queued first, then a few quiet
 * accounts. With the legacy job the quiet accounts wait behind the busy one and bad data gets written;
 * with the fixed job they don't. Run it once per handler, then compare with profiles:report.
 */
class RunWorkload extends Command
{
    protected $signature = 'profiles:workload
        {--handler=fixed : legacy or fixed}
        {--busy-profiles=20 : profiles in the busy account}
        {--busy-jobs=5 : refresh requests queued per busy profile}
        {--accounts=5 : number of quiet accounts}
        {--per-account=3 : profiles per quiet account}
        {--keep-state : do not reset profiles and the simulated upstream first}';

    protected $description = 'Queue a repeatable refresh workload (busy account + quiet accounts) against the simulated upstream';

    public function handle(): int
    {
        if (config('fansapi.driver') !== 'simulated') {
            $this->error('Set FANSAPI_DRIVER=simulated for the workload (in .env, then restart Horizon). It would otherwise spend real API credits.');

            return self::FAILURE;
        }

        $handler = $this->option('handler');
        if (! in_array($handler, ['legacy', 'fixed'], true)) {
            $this->error('--handler must be legacy or fixed');

            return self::FAILURE;
        }

        $runId = $handler.'-'.now()->format('His').'-'.Str::lower(Str::random(4));
        $busy = config('fansapi.simulated.busy_account');

        if (! $this->option('keep-state')) {
            $this->reset();
        }

        $profiles = $this->seed($busy);

        $queued = 0;
        $jobClass = $handler === 'legacy' ? LegacyRefreshProfileJob::class : RefreshProfileJob::class;

        // Busy account first, all its requests, so it sits at the front of the FIFO queue.
        $busyRepeat = (int) $this->option('busy-jobs');
        foreach ($profiles['busy'] as $profile) {
            for ($i = 0; $i < $busyRepeat; $i++) {
                $jobClass::dispatch($profile->id, $profile->account, $runId);
                $queued++;
            }
        }

        foreach ($profiles['quiet'] as $profile) {
            $jobClass::dispatch($profile->id, $profile->account, $runId);
            $queued++;
        }

        $this->info("Run {$runId}: {$queued} refresh requests sent to the '".config('fansapi.refresh.queue')."' queue.");
        if ($handler === 'fixed') {
            $this->line('Duplicates for the same profile are dropped while one is queued (ShouldBeUnique), so fewer jobs actually enter the queue.');
        }
        $this->line('Watch Horizon at /horizon, then run:');
        $this->line("  php artisan profiles:report {$runId}");

        return self::SUCCESS;
    }

    /** @return array{busy: list<Profile>, quiet: list<Profile>} */
    private function seed(string $busy): array
    {
        $baseline = [
            'likes' => 120000,
            'revision' => 10,
            'last_synced_at' => now()->subHours(2),
            'last_attempted_at' => now()->subHours(2),
            'last_outcome' => 'updated',
            'last_error' => null,
            'consecutive_failures' => 0,
        ];

        $out = ['busy' => [], 'quiet' => []];

        for ($i = 1; $i <= (int) $this->option('busy-profiles'); $i++) {
            $out['busy'][] = Profile::updateOrCreate(['username' => "{$busy}-{$i}"], ['account' => $busy] + $baseline);
        }

        for ($a = 1; $a <= (int) $this->option('accounts'); $a++) {
            for ($p = 1; $p <= (int) $this->option('per-account'); $p++) {
                $out['quiet'][] = Profile::updateOrCreate(['username' => "account{$a}-creator{$p}"], ['account' => "account{$a}"] + $baseline);
            }
        }

        return $out;
    }

    private function reset(): void
    {
        SimulatedProfileSource::reset();

        // Release the unique-job locks left by a previous run, one per profile.
        // Not Cache::flush(): that would also wipe queue:restart's marker and stop every running worker.
        Profile::query()->select('id')->lazyById(500)->each(function (Profile $p) {
            Cache::lock('laravel_unique_job:'.RefreshProfileJob::class.':'.$p->id)->forceRelease();
        });
        // Attempt counters are keyed by job UUID, so new jobs never reuse old counters.

        $queue = config('fansapi.refresh.queue');
        Redis::connection(config('queue.connections.redis.connection', 'default'))
            ->del("queues:{$queue}", "queues:{$queue}:delayed", "queues:{$queue}:reserved");

        $this->line('Reset: simulated upstream, unique-job locks and the profiles queue cleared; profiles set back to 120,000 likes / revision 10.');
    }
}