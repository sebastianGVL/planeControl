<?php

namespace App\Infrastructure\Sharding;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ShardClaimer
{
    public function __construct(
        private readonly string $podId,
        private readonly int $shardCount,
        private readonly int $leaseTtlSeconds,
    ) {}

    public function tick(): void
    {
        $now    = CarbonImmutable::now();
        $expiry = $now->addSeconds($this->leaseTtlSeconds);

        // 1. Renew owned leases.
        DB::table('shard_leases')
            ->where('owner_pod', $this->podId)
            ->where('expires_at', '>', $now)
            ->update([
                'expires_at' => $expiry,
                'renewed_at' => $now,
            ]);

        // 2. Compute fair-share target. Count distinct active peers (including this pod
        //    if it owns anything; otherwise add 1 to represent "us joining").
        $peersWithLeases = (int) DB::table('shard_leases')
            ->where('expires_at', '>', $now)
            ->distinct('owner_pod')
            ->count('owner_pod');

        $hasOwnedAny = DB::table('shard_leases')
            ->where('owner_pod', $this->podId)
            ->where('expires_at', '>', $now)
            ->exists();

        $activePeers = max(1, $peersWithLeases + ($hasOwnedAny ? 0 : 1));

        $target = (int) ceil($this->shardCount / $activePeers);
        $currentlyOwned = (int) DB::table('shard_leases')
            ->where('owner_pod', $this->podId)
            ->where('expires_at', '>', $now)
            ->count();

        $deficit = $target - $currentlyOwned;

        // 3a. Shed surplus shards when this pod is over-allocated.
        if ($deficit < 0) {
            $toRelease = DB::table('shard_leases')
                ->where('owner_pod', $this->podId)
                ->where('expires_at', '>', $now)
                ->orderByDesc('shard_id')
                ->limit(-$deficit)
                ->pluck('shard_id');

            DB::table('shard_leases')
                ->whereIn('shard_id', $toRelease)
                ->where('owner_pod', $this->podId)
                ->delete();

            return;
        }

        if ($deficit === 0) return;

        // 3b. Evict excess shards from over-allocated peers to make room.
        DB::statement(<<<SQL
            DELETE FROM shard_leases
            WHERE shard_id IN (
                SELECT l.shard_id
                FROM shard_leases l
                WHERE l.owner_pod <> ?
                  AND l.expires_at > now()
                  AND (
                    SELECT COUNT(*) FROM shard_leases l2
                    WHERE l2.owner_pod = l.owner_pod
                      AND l2.expires_at > now()
                  ) > ?
                ORDER BY l.shard_id DESC
                LIMIT ?
            )
        SQL, [$this->podId, $target, $deficit]);

        // 3c. Claim free or expired shards.
        DB::statement(<<<SQL
            WITH candidate_shards AS (
                SELECT s.shard_id
                FROM generate_series(0, ?) AS s(shard_id)
                LEFT JOIN shard_leases l ON l.shard_id = s.shard_id
                WHERE l.shard_id IS NULL
                   OR l.expires_at <= now()
                ORDER BY s.shard_id
                LIMIT ?
            )
            INSERT INTO shard_leases (shard_id, owner_pod, expires_at, renewed_at)
            SELECT cs.shard_id, ?, ?, ?
            FROM candidate_shards cs
            ON CONFLICT (shard_id) DO UPDATE
              SET owner_pod  = EXCLUDED.owner_pod,
                  expires_at = EXCLUDED.expires_at,
                  renewed_at = EXCLUDED.renewed_at
              WHERE shard_leases.expires_at <= now()
        SQL, [
            $this->shardCount - 1,
            $deficit,
            $this->podId,
            $expiry,
            $now,
        ]);
    }
}
