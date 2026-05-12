<?php

namespace App\Console\Commands;

use App\Infrastructure\Reconciler\ReconcilerWorker;
use Illuminate\Console\Command;

final class ReconcilerWork extends Command
{
    protected $signature = 'reconciler:work';
    protected $description = 'Long-running daemon: drain charger_work_queue';

    private bool $shouldShutdown = false;

    public function handle(ReconcilerWorker $worker): int
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->shouldShutdown = true; });
        pcntl_signal(SIGINT,  function () { $this->shouldShutdown = true; });

        $idleMs = (int) config('control_plane.reconciler.idle_poll_ms', 20);
        $idleSleepUs = $idleMs * 1_000;

        $this->info("reconciler:work started — idle poll {$idleMs}ms");

        while (!$this->shouldShutdown) {
            try {
                $processed = $worker->tick();
                if ($processed === 0) {
                    usleep($idleSleepUs);
                }
            } catch (\Throwable $e) {
                $this->error("tick failed: " . $e->getMessage());
                usleep(500_000);
            }
        }

        $this->info('reconciler:work shutting down cleanly');
        return self::SUCCESS;
    }
}
