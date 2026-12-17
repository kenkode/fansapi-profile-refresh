<?php

namespace App\Console\Commands;

use App\Actions\LegacyRefreshProfileAction;
use App\Actions\RefreshProfileAction;
use App\Models\Profile;
use App\Support\IncidentScenarios;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class ReproduceIncident extends Command
{
    protected $signature = 'incident:reproduce
        {--handler=both : legacy, fixed or both}
        {--keep : keep the incident-* profiles afterwards for inspection}';

    protected $description = 'Run the incident cases from the brief against the broken and the fixed handler and show what each stores';

    public function handle(LegacyRefreshProfileAction $legacy, RefreshProfileAction $fixed): int
    {
        $which = $this->option('handler');
        $runId = 'incident-'.Str::lower(Str::random(6));
        $handlers = array_filter([
            'legacy' => in_array($which, ['legacy', 'both'], true) ? $legacy : null,
            'fixed' => in_array($which, ['fixed', 'both'], true) ? $fixed : null,
        ]);

        $rows = [];
        $passed = array_fill_keys(array_keys($handlers), 0);

        foreach (IncidentScenarios::cases() as $case => $definition) {
            $e = $definition['expect'];
            $row = [$case, $this->fmt($e['likes'], $e['revision'], $e['synced'])];

            foreach ($handlers as $name => $handler) {
                $r = IncidentScenarios::run($case, $handler, $name, $runId);
                $passed[$name] += $r['pass'] ? 1 : 0;
                $row[] = ($r['pass'] ? 'OK  ' : 'BAD ').$this->fmt($r['likes'], $r['revision'], $r['synced']);
                $row[] = implode(' > ', $r['outcomes']);
            }

            $rows[] = $row;
        }

        $headers = ['case', 'expected (likes / rev / synced)'];
        foreach (array_keys($handlers) as $name) {
            $headers[] = "{$name}: stored";
            $headers[] = "{$name}: recorded outcome";
        }

        $this->table($headers, $rows);

        $total = count(IncidentScenarios::cases());
        foreach ($passed as $name => $count) {
            $this->line(sprintf('%-7s %d/%d cases correct', $name, $count, $total));
        }
        $this->line("Run id: {$runId} (rows in profile_refresh_logs)");

        if (! $this->option('keep')) {
            Profile::query()->where('account', 'incident')->delete();
        }

        return isset($handlers['fixed']) && $passed['fixed'] !== $total ? self::FAILURE : self::SUCCESS;
    }

    private function fmt(?int $likes, ?int $revision, bool $synced): string
    {
        return sprintf('%s / %s / %s', $likes === null ? 'null' : number_format($likes), $revision ?? 'null', $synced ? 'yes' : 'no');
    }
}
