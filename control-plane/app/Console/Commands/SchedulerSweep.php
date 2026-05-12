<?php

namespace App\Console\Commands;

use App\Infrastructure\Scheduler\SchedulerSweeper;
use Illuminate\Console\Command;

final class SchedulerSweep extends Command
{
    protected $signature = 'scheduler:sweep';
    protected $description = 'Long-running daemon: fire due scheduled_reconciles and trigger resolves';

    private bool $shouldShutdown = false;

    public function handle(SchedulerSweeper $sweeper): int
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->shouldShutdown = true; });
        pcntl_signal(SIGINT,  function () { $this->shouldShutdown = true; });

        $idleMs = (int) config('control_plane.scheduler.idle_poll_ms', 1000);
        $idleSleepUs = $idleMs * 1_000;

        $this->info("scheduler:sweep started — idle poll {$idleMs}ms");

        while (!$this->shouldShutdown) {
            try {
                $processed = $sweeper->tick();
                if ($processed === 0) {
                    usleep($idleSleepUs);
                }
            } catch (\Throwable $e) {
                $this->error("tick failed: " . $e->getMessage());
                usleep(500_000);
            }
        }

        $this->info('scheduler:sweep shutting down cleanly');
        return self::SUCCESS;
    }
}
