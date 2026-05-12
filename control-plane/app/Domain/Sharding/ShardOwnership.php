<?php

namespace App\Domain\Sharding;

interface ShardOwnership
{
    /** @return string[] group UUIDs owned by this pod right now */
    public function ownedGroupIds(): array;

    /** @return string[] charger UUIDs in owned groups (used by reconciler claim) */
    public function ownedChargerIds(): array;

    /** @return int[] raw shard IDs (for diagnostics + the claimer) */
    public function ownedShardIds(): array;
}
