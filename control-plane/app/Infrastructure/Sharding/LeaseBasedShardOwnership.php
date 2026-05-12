<?php

namespace App\Infrastructure\Sharding;

use App\Domain\Sharding\ShardOwnership;
use Illuminate\Support\Facades\DB;

final class LeaseBasedShardOwnership implements ShardOwnership
{
    public function __construct(
        private readonly string $podId,
        private readonly int $shardCount,
    ) {}

    public function ownedShardIds(): array
    {
        return DB::table('shard_leases')
            ->where('owner_pod', $this->podId)
            ->where('expires_at', '>', now())
            ->pluck('shard_id')
            ->map(fn($v) => (int) $v)
            ->all();
    }

    public function ownedGroupIds(): array
    {
        $shards = $this->ownedShardIds();
        if (empty($shards)) return [];

        return DB::table('groups')
            ->whereRaw('abs(hashtextextended(id::text, 0)) % ? = ANY(?::int[])',
                [$this->shardCount, '{' . implode(',', $shards) . '}'])
            ->pluck('id')
            ->all();
    }

    public function ownedChargerIds(): array
    {
        $groupIds = $this->ownedGroupIds();
        if (empty($groupIds)) return [];

        return DB::table('chargers')
            ->whereIn('group_id', $groupIds)
            ->pluck('id')
            ->all();
    }
}
