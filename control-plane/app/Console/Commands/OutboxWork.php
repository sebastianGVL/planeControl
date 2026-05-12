<?php

namespace App\Console\Commands;

use App\Infrastructure\Outbox\OutboxPoller;
use Illuminate\Console\Command;

final class OutboxWork extends Command
{
    protected $signature = 'outbox:work';
    protected $description = 'Long-running daemon: poll outbox_events and trigger resolves';

    private bool $shouldShutdown = false;

    public function handle(OutboxPoller $poller): int
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->shouldShutdown = true; });
        pcntl_signal(SIGINT,  function () { $this->shouldShutdown = true; });

        $idleMs = (int) config('control_plane.outbox.idle_poll_ms', 50);
        $idleSleepUs = $idleMs * 1_000;

        $this->info("outbox:work started — idle poll {$idleMs}ms");

        while (!$this->shouldShutdown) {
            try {
                $processed = $poller->tick();
                if ($processed === 0) {
                    usleep($idleSleepUs);
                }
            } catch (\Throwable $e) {
                $this->error("tick failed: " . $e->getMessage());
                usleep(500_000);
            }
        }

        $this->info('outbox:work shutting down cleanly');
        return self::SUCCESS;
    }
}
