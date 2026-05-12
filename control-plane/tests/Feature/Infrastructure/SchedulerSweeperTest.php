<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Scheduler\SchedulerSweeper;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SchedulerSweeperTest extends TestCase
{
    use RefreshDatabase;

    private function bootstrapGroupAndCharger(): array
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        return [$g, $c];
    }

    private function insertScheduled(GroupId $g, CarbonImmutable $fireAt, ?RuleId $ruleId = null): string
    {
        $id = \Ramsey\Uuid\Uuid::uuid4()->toString();
        DB::table('scheduled_reconciles')->insert([
            'id'              => $id,
            'group_id'        => $g->uuid,
            'fire_at'         => $fireAt,
            'reason'          => 'test',
            'source_rule_id'  => $ruleId?->uuid,
        ]);
        return $id;
    }

    public function test_tick_with_empty_table_processes_zero(): void
    {
        $processed = $this->app->make(SchedulerSweeper::class)->tick();
        $this->assertSame(0, $processed);
    }

    public function test_tick_ignores_future_rows(): void
    {
        [$g] = $this->bootstrapGroupAndCharger();
        $this->insertScheduled($g->id, CarbonImmutable::now()->addHour());

        $processed = $this->app->make(SchedulerSweeper::class)->tick();
        $this->assertSame(0, $processed);

        $row = DB::table('scheduled_reconciles')->first();
        $this->assertNull($row->fired_at);
    }

    public function test_tick_fires_due_rows_and_marks_fired_at(): void
    {
        [$g] = $this->bootstrapGroupAndCharger();
        $this->insertScheduled($g->id, CarbonImmutable::now()->subSecond());

        $processed = $this->app->make(SchedulerSweeper::class)->tick();
        $this->assertSame(1, $processed);

        $row = DB::table('scheduled_reconciles')->first();
        $this->assertNotNull($row->fired_at);
    }

    public function test_tick_triggers_resolve_for_each_touched_group(): void
    {
        [$g, $c] = $this->bootstrapGroupAndCharger();
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c->id->uuid, 'amperes' => 7],
        ));

        $this->app->make(\App\Infrastructure\Outbox\OutboxPoller::class)->tick();
        DB::table('desired_states')->truncate();
        DB::table('charger_work_queue')->truncate();

        $this->insertScheduled($g->id, CarbonImmutable::now()->subSecond(), $rule->id);

        $processed = $this->app->make(SchedulerSweeper::class)->tick();
        $this->assertSame(1, $processed);

        $this->assertSame(7, (int) DB::table('desired_states')
            ->where('charger_id', $c->id->uuid)->value('amperes'));
    }

    public function test_tick_does_not_refire_already_fired_rows(): void
    {
        [$g] = $this->bootstrapGroupAndCharger();
        $this->insertScheduled($g->id, CarbonImmutable::now()->subSecond());

        $this->app->make(SchedulerSweeper::class)->tick();
        $second = $this->app->make(SchedulerSweeper::class)->tick();

        $this->assertSame(0, $second, 'fired rows must not be processed twice');
    }
}
