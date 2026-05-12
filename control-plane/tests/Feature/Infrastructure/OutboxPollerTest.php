<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Outbox\OutboxPoller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class OutboxPollerTest extends TestCase
{
    use RefreshDatabase;

    private function setupGroupAndCharger(): array
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        return [$g, $c];
    }

    public function test_tick_with_no_outbox_rows_processes_zero(): void
    {
        $processed = $this->app->make(OutboxPoller::class)->tick();
        $this->assertSame(0, $processed);
    }

    public function test_tick_processes_pending_rows_and_marks_them(): void
    {
        [$g, $c] = $this->setupGroupAndCharger();
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c->id->uuid, 'amperes' => 10],
        ));
        $this->assertSame(1, DB::table('outbox_events')->whereNull('processed_at')->count());

        $processed = $this->app->make(OutboxPoller::class)->tick();
        $this->assertSame(1, $processed);

        $this->assertSame(0, DB::table('outbox_events')->whereNull('processed_at')->count());
        $this->assertSame(1, DB::table('outbox_events')->whereNotNull('processed_at')->count());
    }

    public function test_tick_invokes_resolve_for_each_touched_group(): void
    {
        $g1 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g1', 200));
        $g2 = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g2', 200));
        $c1 = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput($g1->id->uuid, 'c', 'sn-a', 32, false));
        $c2 = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput($g2->id->uuid, 'c', 'sn-b', 32, false));

        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g1->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c1->id->uuid, 'amperes' => 5],
        ));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g2->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c2->id->uuid, 'amperes' => 15],
        ));

        $processed = $this->app->make(OutboxPoller::class)->tick();
        $this->assertSame(2, $processed);

        $this->assertSame(5, (int) DB::table('desired_states')->where('charger_id', $c1->id->uuid)->value('amperes'));
        $this->assertSame(15, (int) DB::table('desired_states')->where('charger_id', $c2->id->uuid)->value('amperes'));
    }

    public function test_tick_coalesces_multiple_events_for_same_group(): void
    {
        [$g, $c] = $this->setupGroupAndCharger();
        for ($i = 0; $i < 5; $i++) {
            $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
                $g->id->uuid, 'src', RuleType::FixedCap, 800,
                ['target_charger_id' => $c->id->uuid, 'amperes' => $i + 1],
            ));
        }

        $processed = $this->app->make(OutboxPoller::class)->tick();
        $this->assertSame(5, $processed);

        $this->assertSame(5, (int) DB::table('desired_states')->where('charger_id', $c->id->uuid)->value('amperes'));
    }
}
