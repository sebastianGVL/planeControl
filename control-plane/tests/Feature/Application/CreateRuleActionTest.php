<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CreateRuleActionTest extends TestCase
{
    use RefreshDatabase;

    private function bootstrapGroupAndCharger(int $maxAmperes = 200, int $hardwareMax = 32): array
    {
        $group = $this->app->make(CreateGroupAction::class)
            ->execute(new CreateGroupInput('g', $maxAmperes));
        $charger = $this->app->make(CreateChargerAction::class)->execute(
            new CreateChargerInput($group->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), $hardwareMax, false)
        );
        return [$group, $charger];
    }

    public function test_creates_rule_and_publishes_outbox_in_same_transaction(): void
    {
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $action = $this->app->make(CreateRuleAction::class);

        $rule = $action->execute(new CreateRuleInput(
            groupId: $group->id->uuid,
            source: 'partner-x',
            type: RuleType::FixedCap,
            priority: 800,
            params: ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
        ));

        $this->assertSame(RuleStatus::Active, $rule->status);

        // Rule row exists.
        $ruleRow = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $this->assertNotNull($ruleRow);
        $this->assertNull($ruleRow->superseded_at);

        // Outbox row written in same tx (§7.2 invariant).
        $outboxRows = DB::table('outbox_events')->where('group_id', $group->id->uuid)->get();
        $this->assertCount(1, $outboxRows);
        $this->assertSame('rule_changed', $outboxRows->first()->type);
        $payload = json_decode($outboxRows->first()->payload, true);
        $this->assertSame($rule->id->uuid, $payload['rule_id']);
    }

    public function test_supersedes_existing_active_for_same_source(): void
    {
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $action = $this->app->make(CreateRuleAction::class);

        $first = $action->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 600,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 15],
        ));
        $second = $action->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 600,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 8],
        ));

        $firstRow = DB::table('rules')->where('id', $first->id->uuid)->first();
        $secondRow = DB::table('rules')->where('id', $second->id->uuid)->first();
        $this->assertNotNull($firstRow->superseded_at);
        $this->assertNull($secondRow->superseded_at);

        // Two outbox events (one per write).
        $count = DB::table('outbox_events')->where('group_id', $group->id->uuid)->count();
        $this->assertSame(2, $count);
    }

    public function test_schedules_wake_up_for_effective_until(): void
    {
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $action = $this->app->make(CreateRuleAction::class);

        $until = CarbonImmutable::parse('2026-05-13T10:00:00+00:00');
        $rule = $action->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
            effectiveUntil: $until,
        ));

        $scheduledRows = DB::table('scheduled_reconciles')
            ->where('source_rule_id', $rule->id->uuid)
            ->get();
        $this->assertCount(1, $scheduledRows);
        $this->assertStringContainsString('expiry', $scheduledRows->first()->reason);
    }

    public function test_schedules_wake_ups_for_scheduled_cap_periods(): void
    {
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $action = $this->app->make(CreateRuleAction::class);

        $rule = $action->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::ScheduledCap, 500,
            params: [
                'target_charger_id' => $charger->id->uuid,
                'periods' => [
                    ['from' => '2026-05-12T18:00:00+00:00', 'to' => '2026-05-12T22:00:00+00:00', 'amperes' => 5],
                    ['from' => '2026-05-13T18:00:00+00:00', 'to' => '2026-05-13T22:00:00+00:00', 'amperes' => 5],
                ],
            ],
        ));

        // 2 periods × 2 boundaries each = 4 scheduled rows.
        $rows = DB::table('scheduled_reconciles')->where('source_rule_id', $rule->id->uuid)->count();
        $this->assertSame(4, $rows);
    }

    public function test_invalid_params_throws_before_transaction_starts(): void
    {
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $action = $this->app->make(CreateRuleAction::class);

        try {
            $action->execute(new CreateRuleInput(
                $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
                params: ['target_charger_id' => 'not-a-uuid', 'amperes' => 10],
            ));
            $this->fail('expected InvalidRuleParamsException');
        } catch (InvalidRuleParamsException) {
            // expected
        }

        // No rule, no outbox row.
        $this->assertSame(0, DB::table('rules')->count());
        $this->assertSame(0, DB::table('outbox_events')->count());
    }

    public function test_failure_inside_transaction_rolls_back_rule_and_scheduled_rows(): void
    {
        // Bind a fake OutboxRepository that throws on publish().
        // The transaction order in CreateRuleAction is: supersedeAndInsert →
        // outbox->publish → scheduler->schedule. By throwing in publish, we
        // exercise: the rule row has been INSERTed, the outbox row attempt
        // throws → the whole tx must roll back → no rule, no scheduled rows.
        $this->app->bind(
            \App\Domain\State\OutboxRepository::class,
            fn() => new class implements \App\Domain\State\OutboxRepository {
                public function publish(string $type, \App\Domain\Common\GroupId $groupId, array $payload): void
                {
                    throw new \RuntimeException('simulated outbox failure');
                }
            },
        );

        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $action = $this->app->make(\App\Application\Actions\CreateRuleAction::class);

        try {
            $action->execute(new \App\Application\Actions\Inputs\CreateRuleInput(
                groupId: $group->id->uuid,
                source: 'partner-x',
                type: \App\Domain\Rule\RuleType::FixedCap,
                priority: 800,
                params: ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
                effectiveUntil: \Carbon\CarbonImmutable::parse('2027-01-01T00:00:00+00:00'),
            ));
            $this->fail('expected the simulated outbox failure to propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated outbox failure', $e->getMessage());
        }

        // The whole transaction must have rolled back:
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('rules')->count(),
            'rule row inserted before the outbox failure must be rolled back');
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('outbox_events')->count(),
            'no outbox rows should exist after rollback');
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('scheduled_reconciles')->count(),
            'no scheduled_reconciles rows should exist after rollback');
    }

    public function test_rule_persists_normalized_params(): void
    {
        // ScheduledCap validation sorts periods by 'from' — verify that normalization persists.
        [$group, $charger] = $this->bootstrapGroupAndCharger();
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::ScheduledCap, 500,
            params: [
                'target_charger_id' => $charger->id->uuid,
                'periods' => [
                    ['from' => '2026-05-13T18:00:00+00:00', 'to' => '2026-05-13T22:00:00+00:00', 'amperes' => 5],
                    ['from' => '2026-05-12T18:00:00+00:00', 'to' => '2026-05-12T22:00:00+00:00', 'amperes' => 5],
                ],
            ],
        ));

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $stored = json_decode($row->params, true);
        $this->assertSame('2026-05-12T18:00:00+00:00', $stored['periods'][0]['from'],
            'periods must be sorted ascending by from');
    }
}
