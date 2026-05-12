<?php

namespace App\Console\Commands;

use App\Domain\Common\ChargerId;
use App\Domain\Sharding\ShardOwnership;
use App\Domain\State\WorkQueueRepository;
use Illuminate\Console\Command;

final class BootConverge extends Command
{
    protected $signature = 'boot:converge';
    protected $description = 'One-shot: re-enqueue every owned charger to repair drift after a process restart (§9.4, §S10)';

    public function handle(
        WorkQueueRepository $workQueue,
        ShardOwnership $shards,
    ): int {
        $count = 0;
        foreach ($shards->ownedChargerIds() as $chargerIdStr) {
            $workQueue->enqueueOrMarkDirty(new ChargerId($chargerIdStr));
            $count++;
        }

        $this->info("boot:converge enqueued $count chargers");
        return self::SUCCESS;
    }
}
