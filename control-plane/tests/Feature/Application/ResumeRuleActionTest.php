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
use App\Application\Actions\ResumeRuleAction;
use App\Domain\Common\RuleId;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ResumeRuleActionTest extends TestCase
{
    use RefreshDatabase;

    private function makePausedRule(): \App\Domain\Rule\Rule
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)
            ->execute(new CreateChargerInput($group->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false));
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
        ));
        $this->app->make(PauseRuleAction::class)->execute(new PauseRuleInput($rule->id->uuid, by: 'ops', reason: 'm'));
        DB::table('outbox_events')->truncate();
        return $rule;
    }

    public function test_resumes_paused_rule_and_clears_metadata(): void
    {
        $rule = $this->makePausedRule();
        $resumed = $this->app->make(ResumeRuleAction::class)->execute(new RuleId($rule->id->uuid));

        $this->assertSame(RuleStatus::Active, $resumed->status);
        $this->assertNull($resumed->pausedBy);
        $this->assertNull($resumed->pauseReason);
        $this->assertNull($resumed->pausedUntil);
    }

    public function test_resume_emits_outbox_event(): void
    {
        $rule = $this->makePausedRule();
        $this->app->make(ResumeRuleAction::class)->execute(new RuleId($rule->id->uuid));
        $this->assertSame(1, DB::table('outbox_events')->count());
    }

    public function test_idempotent_resume_does_not_emit_extra_outbox_event(): void
    {
        $rule = $this->makePausedRule();
        $action = $this->app->make(ResumeRuleAction::class);
        $action->execute(new RuleId($rule->id->uuid));
        $action->execute(new RuleId($rule->id->uuid));
        $this->assertSame(1, DB::table('outbox_events')->count());
    }
}
