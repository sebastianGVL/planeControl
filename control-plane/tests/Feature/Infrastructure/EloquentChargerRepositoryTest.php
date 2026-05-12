<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Charger\Charger;
use App\Domain\Charger\ChargerNotFoundException;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Infrastructure\Persistence\Eloquent\EloquentChargerRepository;
use App\Infrastructure\Persistence\Eloquent\EloquentGroupRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EloquentChargerRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentChargerRepository $repo;
    private EloquentGroupRepository $groupRepo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo      = $this->app->make(EloquentChargerRepository::class);
        $this->groupRepo = $this->app->make(EloquentGroupRepository::class);
    }

    private function makeGroup(int $maxAmperes = 200): GroupId
    {
        $id = GroupId::generate();
        $now = CarbonImmutable::now();
        $this->groupRepo->save(new Group($id, 'g', new Amperes($maxAmperes), $now, $now));
        return $id;
    }

    public function test_save_then_by_id_roundtrips(): void
    {
        $gid = $this->makeGroup();
        $cid = ChargerId::generate();
        $now = CarbonImmutable::now();
        $c = new Charger($cid, $gid, 'C-001', 'OCPP-SN-001', new Amperes(32), true, $now, $now);

        $this->repo->save($c);

        $fetched = $this->repo->byId($cid);
        $this->assertTrue($cid->equals($fetched->id));
        $this->assertTrue($gid->equals($fetched->groupId));
        $this->assertSame('OCPP-SN-001', $fetched->externalId);
        $this->assertSame(32, $fetched->hardwareMax->value);
        $this->assertTrue($fetched->confirmationRequired);
    }

    public function test_by_id_throws_when_missing(): void
    {
        $this->expectException(ChargerNotFoundException::class);
        $this->repo->byId(ChargerId::generate());
    }

    public function test_for_group_returns_keyed_array_with_only_matching_chargers(): void
    {
        $g1 = $this->makeGroup();
        $g2 = $this->makeGroup();
        $now = CarbonImmutable::now();

        $a = new Charger(ChargerId::generate(), $g1, 'a', 'sn-a', new Amperes(16), false, $now, $now);
        $b = new Charger(ChargerId::generate(), $g1, 'b', 'sn-b', new Amperes(16), false, $now, $now);
        $c = new Charger(ChargerId::generate(), $g2, 'c', 'sn-c', new Amperes(16), false, $now, $now);

        $this->repo->save($a);
        $this->repo->save($b);
        $this->repo->save($c);

        $forG1 = $this->repo->forGroup($g1);
        $this->assertCount(2, $forG1);
        $this->assertArrayHasKey($a->id->uuid, $forG1);
        $this->assertArrayHasKey($b->id->uuid, $forG1);
        $this->assertArrayNotHasKey($c->id->uuid, $forG1);
    }

    public function test_external_id_is_unique_across_groups(): void
    {
        $g1 = $this->makeGroup();
        $g2 = $this->makeGroup();
        $now = CarbonImmutable::now();
        $this->repo->save(new Charger(ChargerId::generate(), $g1, 'a', 'dup-sn', new Amperes(16), false, $now, $now));

        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->repo->save(new Charger(ChargerId::generate(), $g2, 'b', 'dup-sn', new Amperes(16), false, $now, $now));
    }
}
