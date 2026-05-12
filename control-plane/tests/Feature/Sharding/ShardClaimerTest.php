<?php

namespace Tests\Feature\Sharding;

use App\Infrastructure\Sharding\ShardClaimer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ShardClaimerTest extends TestCase
{
    use RefreshDatabase;

    private function claimer(string $podId, int $shardCount = 256, int $ttl = 30): ShardClaimer
    {
        return new ShardClaimer(podId: $podId, shardCount: $shardCount, leaseTtlSeconds: $ttl);
    }

    public function test_first_tick_claims_full_shard_space_when_alone(): void
    {
        $c = $this->claimer('pod-a');
        $c->tick();

        $owned = DB::table('shard_leases')->where('owner_pod', 'pod-a')->count();
        $this->assertSame(256, $owned, 'with only one pod, claim the whole space');
    }

    public function test_tick_renews_expiring_leases(): void
    {
        $c = $this->claimer('pod-a', ttl: 60);
        DB::table('shard_leases')->insert([
            'shard_id'   => 5,
            'owner_pod'  => 'pod-a',
            'expires_at' => CarbonImmutable::now()->addSecond(),
            'renewed_at' => CarbonImmutable::now()->subMinute(),
        ]);

        $c->tick();

        $row = DB::table('shard_leases')->where('shard_id', 5)->first();
        $this->assertSame('pod-a', $row->owner_pod);
        $this->assertGreaterThan(
            CarbonImmutable::now()->addSeconds(30)->getTimestamp(),
            CarbonImmutable::parse($row->expires_at)->getTimestamp(),
            'renewal should extend expires_at by close to ttl',
        );
    }

    public function test_tick_picks_up_expired_leases_from_dead_pods(): void
    {
        DB::table('shard_leases')->insert([
            'shard_id'   => 10,
            'owner_pod'  => 'pod-DEAD',
            'expires_at' => CarbonImmutable::now()->subSecond(),
            'renewed_at' => CarbonImmutable::now()->subMinute(),
        ]);

        $c = $this->claimer('pod-a');
        $c->tick();

        $row = DB::table('shard_leases')->where('shard_id', 10)->first();
        $this->assertSame('pod-a', $row->owner_pod);
    }

    public function test_tick_does_not_steal_live_leases_from_other_pods(): void
    {
        DB::table('shard_leases')->insert([
            'shard_id'   => 20,
            'owner_pod'  => 'pod-OTHER',
            'expires_at' => CarbonImmutable::now()->addMinute(),
            'renewed_at' => CarbonImmutable::now(),
        ]);

        $c = $this->claimer('pod-a');
        $c->tick();

        $row = DB::table('shard_leases')->where('shard_id', 20)->first();
        $this->assertSame('pod-OTHER', $row->owner_pod,
            'must not steal a live lease from another pod');
    }

    public function test_fair_share_split_with_two_peers(): void
    {
        for ($i = 0; $i < 128; $i++) {
            DB::table('shard_leases')->insert([
                'shard_id'   => $i,
                'owner_pod'  => 'pod-other',
                'expires_at' => CarbonImmutable::now()->addMinute(),
                'renewed_at' => CarbonImmutable::now(),
            ]);
        }

        $c = $this->claimer('pod-a');
        $c->tick();

        $ownedByA = DB::table('shard_leases')
            ->where('owner_pod', 'pod-a')
            ->where('expires_at', '>', now())
            ->count();

        $this->assertSame(128, $ownedByA);
    }
}
