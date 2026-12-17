<?php

namespace App\Console\Commands;

use App\Actions\RefreshProfileAction;
use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use App\Services\Profiles\ProfileSource;
use Illuminate\Console\Command;

class FetchProfile extends Command
{
    protected $signature = 'profiles:fetch
        {username=madison420ivy}
        {--account=default : customer account the profile belongs to}
        {--queue : hand it to Horizon instead of running it now}';

    protected $description = 'Fetch one profile (default onlyfans.com/madison420ivy) and store it through the fixed handler';

    public function handle(ProfileSource $source, RefreshProfileAction $action): int
    {
        $profile = Profile::firstOrCreate(
            ['username' => $this->argument('username')],
            ['account' => $this->option('account')],
        );

        if ($this->option('queue')) {
            RefreshProfileJob::dispatch($profile->id, $profile->account, 'manual');
            $this->info("Queued refresh for {$profile->username}. Check /horizon and profile_refresh_logs (run_id = manual).");

            return self::SUCCESS;
        }

        $this->line('Driver: '.config('fansapi.driver'));
        $started = microtime(true);
        $response = $source->fetch($profile->username, $profile->account);
        $outcome = $action->execute($profile, $response, [
            'handler' => 'fixed',
            'run_id' => 'manual',
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        $profile->refresh();
        $fields = is_array($profile->raw_payload) ? count($profile->raw_payload['data'] ?? $profile->raw_payload) : 0;

        $this->table(['field', 'value'], [
            ['outcome', $outcome],
            ['http status', $response->status],
            ['username', $profile->username],
            ['name', $profile->name ?? '-'],
            ['likes', $profile->likes === null ? 'null' : number_format($profile->likes)],
            ['revision', $profile->revision ?? 'null'],
            ['fields stored in raw_payload', $fields],
            ['last_synced_at', $profile->last_synced_at?->toDateTimeString() ?? 'never'],
            ['last_error', $profile->last_error ?? '-'],
            ['peak memory', round(memory_get_peak_usage(true) / 1048576, 1).' MB'],
        ]);

        return in_array($outcome, ['updated', 'verified_unchanged'], true) ? self::SUCCESS : self::FAILURE;
    }
}
