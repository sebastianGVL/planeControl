<?php

namespace App\Console\Commands;

use App\Domain\Common\ChargerId;
use App\Domain\State\WorkQueueRepository;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class BootConverge extends Command
{
    protected $signature = 'boot:converge';
    protected $description = 'One-shot: re-enqueue every charger to repair drift after a process restart (§9.4, §S10)';

    public function handle(WorkQueueRepository $workQueue): int
    {
        $count = 0;
        DB::table('chargers')->orderBy('id')->chunk(500, function ($rows) use ($workQueue, &$count) {
            foreach ($rows as $r) {
                $workQueue->enqueueOrMarkDirty(new ChargerId($r->id));
                $count++;
            }
        });

        $this->info("boot:converge enqueued $count chargers");
        return self::SUCCESS;
    }
}
