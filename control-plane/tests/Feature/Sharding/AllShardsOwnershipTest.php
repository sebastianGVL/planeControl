<?php

namespace Tests\Feature\Sharding;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Sharding\AllShardsOwnership;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AllShardsOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function test_ownedGroupIds_returns_all_groups(): void
    {
        $g1 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g1', 200));
        $g2 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g2', 200));

        $owned = (new AllShardsOwnership(shardCount: 256))->ownedGroupIds();

        $this->assertContains($g1->id->uuid, $owned);
        $this->assertContains($g2->id->uuid, $owned);
        $this->assertCount(2, $owned);
    }

    public function test_ownedChargerIds_returns_all_chargers(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $cA = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'a', 'sn-a', 32, false,
        ));
        $cB = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'b', 'sn-b', 32, false,
        ));

        $owned = (new AllShardsOwnership(shardCount: 256))->ownedChargerIds();

        $this->assertContains($cA->id->uuid, $owned);
        $this->assertContains($cB->id->uuid, $owned);
    }

    public function test_ownedShardIds_returns_full_range(): void
    {
        $shards = (new AllShardsOwnership(shardCount: 256))->ownedShardIds();
        $this->assertCount(256, $shards);
        $this->assertSame(0, $shards[0]);
        $this->assertSame(255, $shards[255]);
    }

    public function test_empty_db_returns_empty_arrays(): void
    {
        $own = new AllShardsOwnership(shardCount: 256);
        $this->assertSame([], $own->ownedGroupIds());
        $this->assertSame([], $own->ownedChargerIds());
    }
}
