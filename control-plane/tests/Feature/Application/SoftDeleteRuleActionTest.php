<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Actions\SoftDeleteRuleAction;
use App\Domain\Common\RuleId;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SoftDeleteRuleActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_stamps_superseded_at_and_emits_outbox(): void
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)
            ->execute(new CreateChargerInput($group->id->uuid, 'c', 'sn', 32, false));
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
            effectiveUntil: CarbonImmutable::parse('2027-01-01T00:00:00+00:00'),
        ));
        DB::table('outbox_events')->truncate();

        $this->app->make(SoftDeleteRuleAction::class)->execute(new RuleId($rule->id->uuid));

        $row = DB::table('rules')->where('id', $rule->id->uuid)->first();
        $this->assertNotNull($row->superseded_at);

        $scheduledRemaining = DB::table('scheduled_reconciles')
            ->where('source_rule_id', $rule->id->uuid)
            ->whereNull('fired_at')->count();
        $this->assertSame(0, $scheduledRemaining, 'unfired wake-ups must be cancelled');

        $this->assertSame(1, DB::table('outbox_events')->count());
    }

    public function test_soft_delete_is_idempotent(): void
    {
        $group = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $charger = $this->app->make(CreateChargerAction::class)
            ->execute(new CreateChargerInput($group->id->uuid, 'c', 'sn-2', 32, false));
        $rule = $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $group->id->uuid, 'partner-x', RuleType::FixedCap, 800,
            ['target_charger_id' => $charger->id->uuid, 'amperes' => 10],
        ));
        DB::table('outbox_events')->truncate();

        $action = $this->app->make(SoftDeleteRuleAction::class);
        $action->execute(new RuleId($rule->id->uuid));
        $action->execute(new RuleId($rule->id->uuid));  // second call: no-op

        $this->assertSame(1, DB::table('outbox_events')->count());
    }
}
