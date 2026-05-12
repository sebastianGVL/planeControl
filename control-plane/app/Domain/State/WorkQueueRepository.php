<?php

namespace App\Domain\State;

use App\Domain\Common\ChargerId;

interface WorkQueueRepository
{
    /**
     * §7.3 contract: a key (chargerId) is in the queue at most once.
     *  - absent      → insert
     *  - present, unclaimed → no-op
     *  - present, claimed   → set dirty=true (worker re-enqueues on completion)
     */
    public function enqueueOrMarkDirty(ChargerId $id): void;

    /** Re-enqueue with a backoff window (sets next_attempt_at). */
    public function requeueWithDelay(ChargerId $id, int $delayMs): void;
}
