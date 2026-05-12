<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\ChargerId;
use App\Domain\Rule\RuleType;
use App\Domain\State\DesiredStateRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ResolveGroupActionTest extends TestCase
{
    use RefreshDatabase;

    private function makeGroupWithChargers(int $maxAmperes, array $hardwareMaxes): array
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', $maxAmperes));
        $create = $this->app->make(CreateChargerAction::class);
        $chargers = [];
        foreach ($hardwareMaxes as $i => $hw) {
            $chargers[] = $create->execute(new CreateChargerInput(
                $g->id->uuid, "c$i", "sn-$i-".bin2hex(random_bytes(3)), $hw, false,
            ));
        }
        return [$g, $chargers];
    }

    public function test_with_no_rules_every_charger_lands_at_hardware_max(): void
    {
        [$g, [$a, $b]] = $this->makeGroupWithChargers(200, [16, 24]);

        $report = $this->app->make(ResolveGroupAction::class)->execute($g->id);

        $changedUuids = array_map(fn(ChargerId $i) => $i->uuid, $report->diff->changedChargers());
        $this->assertCount(2, $changedUuids);
        $this->assertContains($a->id->uuid, $changedUuids);
        $this->assertContains($b->id->uuid, $changedUuids);

        $aDesired = $this->app->make(DesiredStateRepository::class)->forCharger($a->id);
        $this->assertSame(16, $aDesired->amperes->value);
        $this->assertNull($aDesired->sourceRuleId);
    }

    public function test_with_fixed_cap_rule_applies_resolver_decision(): void
    {
        [$g, [$a]] = $this->makeGroupWithChargers(200, [32]);
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'safety', RuleType::FixedCap, 950,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 5],
        ));
        DB::table('charger_work_queue')->truncate();

        $report = $this->app->make(ResolveGroupAction::class)->execute($g->id);

        $aDesired = $this->app->make(DesiredStateRepository::class)->forCharger($a->id);
        $this->assertSame(5, $aDesired->amperes->value);
        $this->assertTrue($rule->id->equals($aDesired->sourceRuleId));

        $this->assertSame(1, DB::table('charger_work_queue')->where('charger_id', $a->id->uuid)->count());
    }

    public function test_unchanged_chargers_are_not_signaled(): void
    {
        [$g, [$a]] = $this->makeGroupWithChargers(200, [32]);
        $action = $this->app->make(ResolveGroupAction::class);

        $action->execute($g->id);
        DB::table('charger_work_queue')->truncate();

        $report = $action->execute($g->id);
        $this->assertSame(0, count($report->diff->changedChargers()));
        $this->assertSame(0, DB::table('charger_work_queue')->count());
    }

    public function test_writes_are_transactional(): void
    {
        [$g, [$a]] = $this->makeGroupWithChargers(200, [32]);
        DB::table('desired_states')->truncate();

        $this->app->bind(
            \App\Domain\State\WorkQueueRepository::class,
            fn() => new class implements \App\Domain\State\WorkQueueRepository {
                public function enqueueOrMarkDirty(ChargerId $id): void { throw new \RuntimeException('boom'); }
                public function requeueWithDelay(ChargerId $id, int $delayMs): void {}
            },
        );

        try {
            $this->app->make(ResolveGroupAction::class)->execute($g->id);
            $this->fail('expected boom');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(0, DB::table('desired_states')->count(),
            'desired_states must roll back when work-queue write fails');
    }
}
