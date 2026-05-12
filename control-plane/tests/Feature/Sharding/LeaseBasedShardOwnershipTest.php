<?php

namespace Tests\Feature\Sharding;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Infrastructure\Sharding\LeaseBasedShardOwnership;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class LeaseBasedShardOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private function leaseShard(int $shardId, string $podId, ?CarbonImmutable $expiresAt = null): void
    {
        DB::table('shard_leases')->insert([
            'shard_id'   => $shardId,
            'owner_pod'  => $podId,
            'expires_at' => $expiresAt ?? CarbonImmutable::now()->addMinute(),
            'renewed_at' => CarbonImmutable::now(),
        ]);
    }

    private function shardForGroup(string $groupId, int $shardCount = 256): int
    {
        $row = DB::select(
            'SELECT abs(hashtextextended(?::text, 0)) % ? AS shard',
            [$groupId, $shardCount],
        );
        return (int) $row[0]->shard;
    }

    public function test_no_leases_yields_empty_ownership(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $own = new LeaseBasedShardOwnership(podId: 'pod-a', shardCount: 256);

        $this->assertSame([], $own->ownedShardIds());
        $this->assertSame([], $own->ownedGroupIds());
        $this->assertSame([], $own->ownedChargerIds());
    }

    public function test_leased_shard_yields_group_when_hash_matches(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-x', 32, false,
        ));

        $shardId = $this->shardForGroup($g->id->uuid);
        $this->leaseShard($shardId, 'pod-a');

        $own = new LeaseBasedShardOwnership(podId: 'pod-a', shardCount: 256);
        $this->assertSame([$shardId], $own->ownedShardIds());
        $this->assertSame([$g->id->uuid], $own->ownedGroupIds());
        $this->assertSame([$c->id->uuid], $own->ownedChargerIds());
    }

    public function test_expired_lease_is_ignored(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));

        $shardId = $this->shardForGroup($g->id->uuid);
        $this->leaseShard($shardId, 'pod-a', CarbonImmutable::now()->subSecond());

        $own = new LeaseBasedShardOwnership(podId: 'pod-a', shardCount: 256);
        $this->assertSame([], $own->ownedShardIds());
        $this->assertSame([], $own->ownedGroupIds());
    }

    public function test_lease_owned_by_another_pod_is_ignored(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));

        $shardId = $this->shardForGroup($g->id->uuid);
        $this->leaseShard($shardId, 'pod-OTHER');

        $own = new LeaseBasedShardOwnership(podId: 'pod-a', shardCount: 256);
        $this->assertSame([], $own->ownedShardIds());
        $this->assertSame([], $own->ownedGroupIds());
    }

    public function test_groups_in_unowned_shards_are_excluded(): void
    {
        $g1 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g1', 200));
        $g2 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g2', 200));

        $shard1 = $this->shardForGroup($g1->id->uuid);
        $shard2 = $this->shardForGroup($g2->id->uuid);

        if ($shard1 === $shard2) {
            $this->markTestSkipped('rare hash collision between freshly generated UUIDs');
        }

        $this->leaseShard($shard1, 'pod-a');

        $own = new LeaseBasedShardOwnership(podId: 'pod-a', shardCount: 256);
        $owned = $own->ownedGroupIds();
        $this->assertContains($g1->id->uuid, $owned);
        $this->assertNotContains($g2->id->uuid, $owned);
    }
}
