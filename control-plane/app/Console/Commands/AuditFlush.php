<?php

namespace App\Console\Commands;

use App\Infrastructure\Audit\BufferedAuditWriter;
use Illuminate\Console\Command;

final class AuditFlush extends Command
{
    protected $signature = 'audit:flush';
    protected $description = 'Long-running daemon: batch-flush buffered audit events';

    private bool $shouldShutdown = false;

    public function handle(BufferedAuditWriter $writer): int
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->shouldShutdown = true; });
        pcntl_signal(SIGINT,  function () { $this->shouldShutdown = true; });

        $intervalMs = (int) config('control_plane.audit.flush_interval_ms', 500);
        $intervalUs = $intervalMs * 1_000;

        $this->info("audit:flush started — interval {$intervalMs}ms");

        while (!$this->shouldShutdown) {
            try {
                $writer->flush();
            } catch (\Throwable $e) {
                $this->error("flush failed: " . $e->getMessage());
            }
            usleep($intervalUs);
        }

        $writer->flush();
        $this->info('audit:flush shutting down cleanly');
        return self::SUCCESS;
    }
}
