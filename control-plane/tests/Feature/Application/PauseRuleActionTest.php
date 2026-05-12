<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Actions\Inputs\PauseRuleInput;
use App\Application\Actions\PauseRuleAction;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PauseRuleActionTest extends TestCase
{
    use RefreshDatabase;

    private function makeRule(): \App\Domain\Rule\Rule
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)
            ->execute(new CreateChargerInput($group->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false));
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
        ));
        DB::table('outbox_events')->truncate();
        return $rule;
    }

    public function test_pauses_active_rule_and_records_metadata(): void
    {
        $rule = $this->makeRule();
        $until = CarbonImmutable::parse('2026-05-13T10:00:00+00:00');
        $result = $this->app->make(PauseRuleAction::class)->execute(new PauseRuleInput(
            $rule->id->uuid, by: 'ops-1', reason: 'maintenance', until: $until,
        ));

        $this->assertSame(RuleStatus::Paused, $result->status);
        $this->assertSame('ops-1', $result->pausedBy);
        $this->assertSame('maintenance', $result->pauseReason);

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $this->assertSame('paused', $row->status);
    }

    public function test_pause_emits_outbox_event(): void
    {
        $rule = $this->makeRule();
        $this->app->make(PauseRuleAction::class)
            ->execute(new PauseRuleInput($rule->id->uuid));

        $count = DB::table('outbox_events')->count();
        $this->assertSame(1, $count);
    }

    public function test_idempotent_pause_does_not_emit_extra_outbox_event(): void
    {
        $rule = $this->makeRule();
        $action = $this->app->make(PauseRuleAction::class);
        $action->execute(new PauseRuleInput($rule->id->uuid));
        $action->execute(new PauseRuleInput($rule->id->uuid));   // second call, no-op
        $action->execute(new PauseRuleInput($rule->id->uuid));   // third call, no-op

        $this->assertSame(1, DB::table('outbox_events')->count());
    }
}
