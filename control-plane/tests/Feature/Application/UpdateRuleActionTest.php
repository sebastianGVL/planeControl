<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Actions\Inputs\UpdateRuleInput;
use App\Application\Actions\UpdateRuleAction;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleNotFoundException;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class UpdateRuleActionTest extends TestCase
{
    use RefreshDatabase;

    private function makeRule(int $priority = 800): array
    {
        $group   = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)
            ->execute(new CreateChargerInput($group->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false));
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, $priority,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
        ));
        DB::table('outbox_events')->truncate();
        DB::table('scheduled_reconciles')->truncate();
        return [$group, $charger, $rule];
    }

    public function test_updates_priority(): void
    {
        [, , $rule] = $this->makeRule(priority: 500);
        $this->app->make(UpdateRuleAction::class)
            ->execute(new UpdateRuleInput($rule->id->uuid, priority: 900));

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $this->assertSame(900, (int) $row->priority);
    }

    public function test_updates_params_via_strategy_validation(): void
    {
        [, $charger, $rule] = $this->makeRule();
        $this->app->make(UpdateRuleAction::class)->execute(new UpdateRuleInput(
            $rule->id->uuid,
            params: ['target_charger_id' => $charger->id->uuid, 'amperes' => 25],
        ));

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $params = json_decode($row->params, true);
        $this->assertSame(25, $params['amperes']);
    }

    public function test_invalid_params_does_not_modify_row(): void
    {
        [, , $rule] = $this->makeRule();
        $action = $this->app->make(UpdateRuleAction::class);
        try {
            $action->execute(new UpdateRuleInput($rule->id->uuid,
                params: ['target_charger_id' => 'bad', 'amperes' => 1]));
            $this->fail('expected InvalidRuleParamsException');
        } catch (InvalidRuleParamsException) { /* expected */ }

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $params = json_decode($row->params, true);
        $this->assertSame(10, $params['amperes'], 'unchanged');
    }

    public function test_publishes_outbox_event(): void
    {
        [$group, , $rule] = $this->makeRule();
        $this->app->make(UpdateRuleAction::class)
            ->execute(new UpdateRuleInput($rule->id->uuid, priority: 700));

        $rows = DB::table('outbox_events')->where('group_id', $group->id->uuid)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('rule_changed', $rows->first()->type);
    }

    public function test_reschedules_when_effectiveUntil_changes(): void
    {
        [, , $rule] = $this->makeRule();
        $this->app->make(UpdateRuleAction::class)->execute(new UpdateRuleInput(
            $rule->id->uuid,
            effectiveUntil: CarbonImmutable::parse('2026-05-13T10:00:00+00:00'),
        ));

        $count = DB::table('scheduled_reconciles')
            ->where('source_rule_id', $rule->id->uuid)->count();
        $this->assertSame(1, $count);
    }

    public function test_throws_when_rule_does_not_exist(): void
    {
        $this->expectException(RuleNotFoundException::class);
        $this->app->make(UpdateRuleAction::class)
            ->execute(new UpdateRuleInput('11111111-1111-4111-8111-111111111111', priority: 100));
    }
}
