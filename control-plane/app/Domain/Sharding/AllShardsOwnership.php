<?php

namespace App\Domain\Sharding;

use Illuminate\Support\Facades\DB;

final class AllShardsOwnership implements ShardOwnership
{
    public function __construct(private readonly int $shardCount) {}

    public function ownedGroupIds(): array
    {
        return DB::table('groups')->pluck('id')->all();
    }

    public function ownedChargerIds(): array
    {
        return DB::table('chargers')->pluck('id')->all();
    }

    public function ownedShardIds(): array
    {
        return range(0, $this->shardCount - 1);
    }
}
