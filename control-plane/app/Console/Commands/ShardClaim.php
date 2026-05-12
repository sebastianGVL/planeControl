<?php

namespace App\Console\Commands;

use App\Infrastructure\Sharding\ShardClaimer;
use Illuminate\Console\Command;

final class ShardClaim extends Command
{
    protected $signature = 'shard:claim';
    protected $description = 'Long-running daemon: renew + claim shard_leases for this pod';

    private bool $shouldShutdown = false;

    public function handle(ShardClaimer $claimer): int
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () { $this->shouldShutdown = true; });
        pcntl_signal(SIGINT,  function () { $this->shouldShutdown = true; });

        $intervalSec = (int) config('control_plane.shards.renew_interval_seconds', 10);

        $this->info("shard:claim started — renew every {$intervalSec}s");

        while (!$this->shouldShutdown) {
            try {
                $claimer->tick();
            } catch (\Throwable $e) {
                $this->error("tick failed: " . $e->getMessage());
            }
            sleep($intervalSec);
        }

        $this->info('shard:claim shutting down cleanly');
        return self::SUCCESS;
    }
}
