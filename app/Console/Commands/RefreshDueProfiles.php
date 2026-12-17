<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfileJob;
use App\Models\Profile;
use Illuminate\Console\Command;

class RefreshDueProfiles extends Command
{
    protected $signature = 'profiles:refresh-due';

    protected $description = 'Queue a refresh for every profile whose next_refresh_at has passed';

    public function handle(): int
    {
        $count = 0;

        // lazyById streams the table in chunks, so memory stays flat however many profiles there are.
        Profile::query()->dueForRefresh()->select(['id', 'account'])->lazyById(500)->each(function (Profile $p) use (&$count) {
            RefreshProfileJob::dispatch($p->id, $p->account, 'scheduled');
            $count++;
        });

        $this->info("Queued {$count} refreshes (duplicates of already-queued profiles are dropped).");

        return self::SUCCESS;
    }
}
