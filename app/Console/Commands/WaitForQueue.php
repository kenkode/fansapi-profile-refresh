<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Queue;

/**
 * Waits until the profiles queue is empty (waiting + delayed + reserved) and stays empty
 * for a few seconds. Used by the verify scripts so a report is never taken mid-run.
 */
class WaitForQueue extends Command
{
    protected $signature = 'profiles:wait
        {--timeout=600 : give up after this many seconds}
        {--settle=8 : seconds the queue must stay empty}';

    protected $description = 'Wait until the profiles queue has fully drained';

    public function handle(): int
    {
        $queue = config('fansapi.refresh.queue');
        $connection = Queue::connection(config('queue.default'));
        $deadline = time() + (int) $this->option('timeout');
        $settle = (int) $this->option('settle');
        $emptySince = null;
        $lastShown = null;

        while (time() < $deadline) {
            // On Redis, size() counts waiting, delayed (retries) and reserved (running) jobs.
            $size = $connection->size($queue);

            if ($size !== $lastShown) {
                $this->line(now()->format('H:i:s')."  jobs left in '{$queue}': {$size}");
                $lastShown = $size;
            }

            if ($size === 0) {
                $emptySince ??= time();
                if (time() - $emptySince >= $settle) {
                    $this->info('Queue drained.');

                    return self::SUCCESS;
                }
            } else {
                $emptySince = null;
            }

            sleep(1);
        }

        $this->error('Timed out waiting for the queue. Are the workers running?');

        return self::FAILURE;
    }
}