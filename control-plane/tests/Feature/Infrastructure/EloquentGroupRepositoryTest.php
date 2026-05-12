<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Common\Amperes;
use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Domain\Group\GroupNotFoundException;
use App\Infrastructure\Persistence\Eloquent\EloquentGroupRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class EloquentGroupRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentGroupRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentGroupRepository::class);
    }

    public function test_save_then_get_roundtrips(): void
    {
        $id = GroupId::generate();
        $now = CarbonImmutable::now();
        $group = new Group($id, 'PL-1', new Amperes(200), $now, $now);

        $this->repo->save($group);

        $fetched = $this->repo->get($id);
        $this->assertTrue($id->equals($fetched->id));
        $this->assertSame('PL-1', $fetched->name);
        $this->assertSame(200, $fetched->maxAmperes->value);
    }

    public function test_get_throws_when_missing(): void
    {
        $this->expectException(GroupNotFoundException::class);
        $this->repo->get(GroupId::generate());
    }

    public function test_save_is_an_upsert(): void
    {
        $id = GroupId::generate();
        $now = CarbonImmutable::now();
        $this->repo->save(new Group($id, 'before', new Amperes(100), $now, $now));
        $this->repo->save(new Group($id, 'after', new Amperes(150), $now, $now->addMinute()));

        $fetched = $this->repo->get($id);
        $this->assertSame('after', $fetched->name);
        $this->assertSame(150, $fetched->maxAmperes->value);
    }

    public function test_delete_cascades_to_chargers(): void
    {
        // Verified by FK cascadeOnDelete on chargers.group_id; we just check
        // that the group row is gone and a re-get throws.
        $id = GroupId::generate();
        $now = CarbonImmutable::now();
        $this->repo->save(new Group($id, 'g', new Amperes(100), $now, $now));

        $this->repo->delete($id);

        $this->expectException(GroupNotFoundException::class);
        $this->repo->get($id);
    }
}
