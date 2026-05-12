<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Rule\RuleType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ObsoletionTest extends TestCase
{
    use RefreshDatabase;

    private function bootstrap(int $maxAmperes = 200): array
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', $maxAmperes));
        $c1 = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $group->id->uuid, 'c1', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        $c2 = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $group->id->uuid, 'c2', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        return [$group, $c1, $c2];
    }

    public function test_second_even_split_sets_effective_until_on_first(): void
    {
        [$g] = $this->bootstrap();
        $action = $this->app->make(CreateRuleAction::class);

        $first = $action->execute(new CreateRuleInput(
            groupId: $g->id->uuid, source: 'fallback-1',
            type: RuleType::EvenSplit, priority: 0, params: [],
        ));

        $firstRowBefore = DB::table('rules')->where('id', $first->id->uuid)->first();
        $this->assertNull($firstRowBefore->effective_until, 'first rule has no expiry initially');

        // Add second even_split (different source).
        $second = $action->execute(new CreateRuleInput(
            groupId: $g->id->uuid, source: 'fallback-2',
            type: RuleType::EvenSplit, priority: 0, params: [],
        ));

        $firstRowAfter = DB::table('rules')->where('id', $first->id->uuid)->first();
        $this->assertNotNull($firstRowAfter->effective_until,
            'first rule must have effective_until set after second is created');
    }

    public function test_second_fixed_cap_on_same_charger_obsoletes_first(): void
    {
        [$g, $c1] = $this->bootstrap();
        $action = $this->app->make(CreateRuleAction::class);

        $first = $action->execute(new CreateRuleInput(
            groupId: $g->id->uuid, source: 'partner-a',
            type: RuleType::FixedCap, priority: 600,
            params: ['target_charger_id' => $c1->id->uuid, 'amperes' => 10],
        ));

        $second = $action->execute(new CreateRuleInput(
            groupId: $g->id->uuid, source: 'partner-b',
            type: RuleType::FixedCap, priority: 800,
            params: ['target_charger_id' => $c1->id->uuid, 'amperes' => 15],
        ));

        $firstRow = DB::table('rules')->where('id', $first->id->uuid)->first();
        $this->assertNotNull($firstRow->effective_until,
            'first fixed_cap on same charger must be obsoleted by second');
    }

    public function test_fixed_caps_on_different_chargers_do_not_obsolete_each_other(): void
    {
        [$g, $c1, $c2] = $this->bootstrap();
        $action = $this->app->make(CreateRuleAction::class);

        $rA = $action->execute(new CreateRuleInput(
            groupId: $g->id->uuid, source: 'sA', type: RuleType::FixedCap, priority: 500,
            params: ['target_charger_id' => $c1->id->uuid, 'amperes' => 10],
        ));
        $rB = $action->execute(new CreateRuleInput(
            groupId: $g->id->uuid, source: 'sB', type: RuleType::FixedCap, priority: 500,
            params: ['target_charger_id' => $c2->id->uuid, 'amperes' => 20],
        ));

        $rowA = DB::table('rules')->where('id', $rA->id->uuid)->first();
        $this->assertNull($rowA->effective_until,
            'fixed_caps on DIFFERENT chargers must not obsolete each other');
    }

    public function test_scheduled_cap_is_exempt(): void
    {
        [$g, $c1] = $this->bootstrap();
        $action = $this->app->make(CreateRuleAction::class);

        $sched = $action->execute(new CreateRuleInput(
            groupId: $g->id->uuid, source: 'tariff', type: RuleType::ScheduledCap, priority: 500,
            params: [
                'target_charger_id' => $c1->id->uuid,
                'periods' => [[
                    'from'    => '2099-01-01T00:00:00+00:00',
                    'to'      => '2099-01-02T00:00:00+00:00',
                    'amperes' => 5,
                ]],
            ],
        ));

        $fixed = $action->execute(new CreateRuleInput(
            groupId: $g->id->uuid, source: 'manual', type: RuleType::FixedCap, priority: 600,
            params: ['target_charger_id' => $c1->id->uuid, 'amperes' => 10],
        ));

        $schedRow = DB::table('rules')->where('id', $sched->id->uuid)->first();
        $this->assertNull($schedRow->effective_until,
            'scheduled_cap must not be obsoleted by a later non-scheduled rule');
    }

    public function test_new_rule_with_same_source_takes_supersede_path_not_obsolete(): void
    {
        // When same (group, source), supersedeAndInsert wins — the old rule gets
        // superseded_at set with reason 'replaced', NOT effective_until.
        [$g, $c1] = $this->bootstrap();
        $action = $this->app->make(CreateRuleAction::class);

        $first = $action->execute(new CreateRuleInput(
            groupId: $g->id->uuid, source: 'partner-x', type: RuleType::FixedCap, priority: 800,
            params: ['target_charger_id' => $c1->id->uuid, 'amperes' => 10],
        ));
        $second = $action->execute(new CreateRuleInput(
            groupId: $g->id->uuid, source: 'partner-x', type: RuleType::FixedCap, priority: 800,
            params: ['target_charger_id' => $c1->id->uuid, 'amperes' => 15],
        ));

        $firstRow = DB::table('rules')->where('id', $first->id->uuid)->first();
        $this->assertNotNull($firstRow->superseded_at);
        $this->assertSame('replaced', $firstRow->supersede_reason);
    }
}
