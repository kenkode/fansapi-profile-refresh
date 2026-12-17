<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Models\ProfileRefreshLog;
use App\Services\Profiles\SimulatedProfileSource;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * What actually happened in a workload run, from the attempt log and the stored data,
 * not from "jobs completed" in Horizon.
 */
class WorkloadReport extends Command
{
    protected $signature = 'profiles:report {run? : run id from profiles:workload (default: latest)}';

    protected $description = 'Summarise a workload run: outcomes, queue wait per account, and whether stored data is correct';

    public function handle(): int
    {
        $runId = $this->argument('run')
            ?? ProfileRefreshLog::query()->whereNotNull('run_id')->where('run_id', 'not like', 'incident-%')->latest('id')->value('run_id');

        if ($runId === null) {
            $this->error('No workload runs found. Start one with profiles:workload.');

            return self::FAILURE;
        }

        /** @var Collection<int, ProfileRefreshLog> $logs */
        $logs = ProfileRefreshLog::query()->where('run_id', $runId)->orderBy('id')->get();
        $busy = config('fansapi.simulated.busy_account');

        $this->info("Run {$runId}: {$logs->count()} upstream attempts logged");

        // 1. Outcomes
        $this->table(['outcome', 'attempts'], $logs->countBy('outcome')->sortDesc()->map(fn ($n, $o) => [$o, $n])->values());

        // 2. Queue wait: busy account vs everyone else, first attempt of each job only
        $firstAttempts = $logs->where('attempt', 1);
        $rows = [];
        foreach (['busy account' => $firstAttempts->where('account', $busy), 'other accounts' => $firstAttempts->where('account', '!=', $busy)] as $label => $group) {
            $waits = $group->pluck('queue_wait_ms')->filter(fn ($v) => $v !== null)->sort()->values();
            $rows[] = [$label, $group->count(), $this->pct($waits, 50), $this->pct($waits, 95), $waits->max() ?? '-'];
        }
        $this->line('Queue wait before the first upstream call (ms):');
        $this->table(['group', 'jobs', 'p50', 'p95', 'max'], $rows);

        // 3. Stored data vs the simulated upstream's truth
        $profiles = Profile::query()->whereIn('id', $logs->pluck('profile_id')->unique())->get();
        $zero = $profiles->where('likes', 0)->count();
        $behind = 0;
        $exact = 0;
        foreach ($profiles as $p) {
            $truth = SimulatedProfileSource::truth($p->username);
            if ($truth === null) {
                continue;
            }
            if ($p->revision === $truth['revision'] && $p->likes === $truth['likes']) {
                $exact++;
            } elseif ($p->revision < $truth['revision'] || $p->likes !== $truth['likes']) {
                $behind++;
            }
        }

        $confirmed = $logs->whereIn('outcome', ProfileRefreshLog::CONFIRMED)->pluck('profile_id')->unique()->count();
        $legacyClaimed = $logs->where('outcome', ProfileRefreshLog::LEGACY_SUCCESS)->count();
        $badWrites = $logs->where('outcome', ProfileRefreshLog::LEGACY_SUCCESS)
            ->filter(fn ($l) => $l->http_status !== 200 || $l->response_likes === null)->count();

        $this->table(['data check', 'value'], [
            ['profiles in run', $profiles->count()],
            ['profiles with likes = 0 (should be 0)', $zero],
            ['profiles matching upstream latest exactly', $exact],
            ['profiles behind or different from upstream', $behind],
            ['profiles with at least one confirmed refresh', $confirmed],
            ['"successful" refreshes the legacy handler claimed', $legacyClaimed],
            ['  of which were 429/500/wrong format (bad writes)', $badWrites],
            ['profiles currently failing (last outcome)', $profiles->whereIn('last_outcome', [ProfileRefreshLog::GAVE_UP, ProfileRefreshLog::INVALID])->count()],
        ]);

        $this->line('Note: "behind" can be normal for the fixed handler if upstream changed after the last refresh, or if a profile gave up after retries. It never means 0 or older data was written.');

        return self::SUCCESS;
    }

    private function pct(Collection $sorted, int $p): string
    {
        if ($sorted->isEmpty()) {
            return '-';
        }

        $index = (int) ceil($p / 100 * $sorted->count()) - 1;

        return (string) $sorted[max(0, $index)];
    }
}
