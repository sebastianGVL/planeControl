<?php

namespace Tests\Feature\Sharding;

use App\Infrastructure\Sharding\LeaseBasedShardOwnership;
use App\Infrastructure\Sharding\ShardClaimer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MultiPodTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_pods_split_the_shard_space_disjointly(): void
    {
        $podA = new ShardClaimer(podId: 'pod-a', shardCount: 256, leaseTtlSeconds: 60);
        $podB = new ShardClaimer(podId: 'pod-b', shardCount: 256, leaseTtlSeconds: 60);

        $podA->tick();
        $podB->tick();

        $ownA = (new LeaseBasedShardOwnership('pod-a', 256))->ownedShardIds();
        $ownB = (new LeaseBasedShardOwnership('pod-b', 256))->ownedShardIds();

        $intersection = array_intersect($ownA, $ownB);
        $this->assertSame([], $intersection,
            'pod-a and pod-b must not own the same shard');

        $union = array_unique(array_merge($ownA, $ownB));
        sort($union);
        $this->assertSame(range(0, 255), $union, 'all 256 shards must be claimed');

        $this->assertGreaterThanOrEqual(127, count($ownA));
        $this->assertLessThanOrEqual(129, count($ownA));
    }

    public function test_pod_b_picks_up_pod_a_shards_after_expiry(): void
    {
        $podA = new ShardClaimer(podId: 'pod-a', shardCount: 256, leaseTtlSeconds: 60);
        $podA->tick();
        $this->assertSame(256, DB::table('shard_leases')->where('owner_pod', 'pod-a')->count());

        // Simulate pod A dying: manually expire all its leases.
        DB::table('shard_leases')
            ->where('owner_pod', 'pod-a')
            ->update(['expires_at' => CarbonImmutable::now()->subSecond()]);

        $podB = new ShardClaimer(podId: 'pod-b', shardCount: 256, leaseTtlSeconds: 60);
        $podB->tick();

        $ownA = (new LeaseBasedShardOwnership('pod-a', 256))->ownedShardIds();
        $ownB = (new LeaseBasedShardOwnership('pod-b', 256))->ownedShardIds();
        $this->assertSame([], $ownA, 'pod-a leases all expired');
        $this->assertSame(256, count($ownB), 'pod-b picked up all 256 shards');
    }
}
