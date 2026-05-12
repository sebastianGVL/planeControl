<?php

namespace App\Domain\State;

use App\Domain\Common\GroupId;

interface OutboxRepository
{
    /**
     * Append an event to the outbox. MUST be called inside the same DB
     * transaction as the rule write that motivated it (§7.2 invariant).
     */
    public function publish(string $type, GroupId $groupId, array $payload): void;
}
