<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use App\Domain\Resolver\Allocation;
use App\Domain\Resolver\DesiredStateMap;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Persistence\Eloquent\EloquentDesiredStateRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class EloquentDesiredStateRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private EloquentDesiredStateRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->app->make(EloquentDesiredStateRepository::class);
    }

    private function makeChargers(int $count): array
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $createCharger = $this->app->make(CreateChargerAction::class);
        $chargers = [];
        for ($i = 0; $i < $count; $i++) {
            $chargers[] = $createCharger->execute(new CreateChargerInput(
                $group->id->uuid, "c$i", "sn-$i-".bin2hex(random_bytes(3)), 32, false,
            ));
        }
        return [$group, $chargers];
    }

    private function makeRule(string $groupIdUuid, string $chargerIdUuid): RuleId
    {
        $rule = $this->app->make(CreateRuleAction::class)->execute(
            new CreateRuleInput(
                groupId: $groupIdUuid,
                source: 'test-src-' . bin2hex(random_bytes(3)),
                type: RuleType::FixedCap,
                priority: 500,
                params: ['target_charger_id' => $chargerIdUuid, 'amperes' => 10],
            ),
        );
        return $rule->id;
    }

    public function test_writeAll_inserts_rows_for_each_charger(): void
    {
        [$group, [$a, $b]] = $this->makeChargers(2);
        $rid = $this->makeRule($group->id->uuid, $a->id->uuid);
        $map = new DesiredStateMap([
            $a->id->uuid => new Allocation(new Amperes(10), $rid),
            $b->id->uuid => new Allocation(new Amperes(20), null),
        ]);

        $this->repo->writeAll($group->id, $map);

        $this->assertSame(2, DB::table('desired_states')->count());
        $rowA = DB::table('desired_states')->where('charger_id', $a->id->uuid)->first();
        $this->assertSame(10, (int) $rowA->amperes);
        $this->assertSame($rid->uuid, $rowA->source_rule_id);
    }

    public function test_writeAll_upserts_existing_rows(): void
    {
        [$group, [$a]] = $this->makeChargers(1);
        $this->repo->writeAll($group->id, new DesiredStateMap([
            $a->id->uuid => new Allocation(new Amperes(10), null),
        ]));
        $this->repo->writeAll($group->id, new DesiredStateMap([
            $a->id->uuid => new Allocation(new Amperes(25), null),
        ]));

        $this->assertSame(1, DB::table('desired_states')->count());
        $row = DB::table('desired_states')->where('charger_id', $a->id->uuid)->first();
        $this->assertSame(25, (int) $row->amperes);
    }

    public function test_forCharger_returns_null_when_missing(): void
    {
        $this->assertNull($this->repo->forCharger(ChargerId::generate()));
    }

    public function test_forCharger_returns_row(): void
    {
        [$group, [$a]] = $this->makeChargers(1);
        $rid = $this->makeRule($group->id->uuid, $a->id->uuid);
        $this->repo->writeAll($group->id, new DesiredStateMap([
            $a->id->uuid => new Allocation(new Amperes(15), $rid),
        ]));

        $row = $this->repo->forCharger($a->id);
        $this->assertSame(15, $row->amperes->value);
        $this->assertTrue($row->sourceRuleId?->equals($rid));
    }

    public function test_forGroup_returns_keyed_array(): void
    {
        [$group, [$a, $b]] = $this->makeChargers(2);
        $this->repo->writeAll($group->id, new DesiredStateMap([
            $a->id->uuid => new Allocation(new Amperes(10), null),
            $b->id->uuid => new Allocation(new Amperes(20), null),
        ]));

        $rows = $this->repo->forGroup($group->id);
        $this->assertCount(2, $rows);
        $this->assertSame(10, $rows[$a->id->uuid]->amperes->value);
    }
}
