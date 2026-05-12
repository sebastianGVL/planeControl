<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\ChargerId;
use App\Domain\State\WorkQueueRepository;
use Illuminate\Support\Facades\DB;

final class EloquentWorkQueueRepository implements WorkQueueRepository
{
    /**
     * §7.3 contract — single atomic UPSERT:
     *
     *   absent              → insert (queued once)
     *   present, unclaimed  → no-op (claimed_at IS NULL → dirty stays false)
     *   present, claimed    → set dirty=true (worker re-enqueues on completion)
     */
    public function enqueueOrMarkDirty(ChargerId $id): void
    {
        DB::statement(<<<SQL
            INSERT INTO charger_work_queue (charger_id, enqueued_at)
            VALUES (?, now())
            ON CONFLICT (charger_id) DO UPDATE
              SET dirty = true
              WHERE charger_work_queue.claimed_at IS NOT NULL
        SQL, [$id->uuid]);
    }

    public function requeueWithDelay(ChargerId $id, int $delayMs): void
    {
        DB::statement(<<<SQL
            INSERT INTO charger_work_queue (charger_id, enqueued_at, next_attempt_at)
            VALUES (?, now(), now() + (? * interval '1 millisecond'))
            ON CONFLICT (charger_id) DO UPDATE
              SET claimed_at      = NULL,
                  claimed_by      = NULL,
                  dirty           = false,
                  next_attempt_at = now() + (EXCLUDED.next_attempt_at - now())
        SQL, [$id->uuid, $delayMs]);
    }
}
