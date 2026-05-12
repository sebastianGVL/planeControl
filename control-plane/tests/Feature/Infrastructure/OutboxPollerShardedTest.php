<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Rule\RuleType;
use App\Domain\Sharding\ShardOwnership;
use App\Infrastructure\Outbox\OutboxPoller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class OutboxPollerShardedTest extends TestCase
{
    use RefreshDatabase;

    public function test_poller_only_processes_outbox_events_for_owned_groups(): void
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
            ['target_charger_id' => $c2->id->uuid, 'amperes' => 7],
        ));

        // Bind a ShardOwnership that owns only g1.
        $this->app->bind(ShardOwnership::class, fn() => new class($g1->id->uuid) implements ShardOwnership {
            public function __construct(private readonly string $only) {}
            public function ownedGroupIds(): array { return [$this->only]; }
            public function ownedChargerIds(): array { return []; }
            public function ownedShardIds(): array { return []; }
        });

        $processed = $this->app->make(OutboxPoller::class)->tick();

        $this->assertSame(1, $processed, 'should process only g1\'s outbox event');

        $this->assertSame(0, DB::table('outbox_events')
            ->where('group_id', $g1->id->uuid)->whereNull('processed_at')->count());
        $this->assertSame(1, DB::table('outbox_events')
            ->where('group_id', $g2->id->uuid)->whereNull('processed_at')->count());

        $this->assertSame(5, (int) DB::table('desired_states')
            ->where('charger_id', $c1->id->uuid)->value('amperes'));
        $this->assertNull(DB::table('desired_states')
            ->where('charger_id', $c2->id->uuid)->value('amperes'));
    }

    public function test_poller_with_empty_ownership_processes_nothing(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput($g->id->uuid, 'c', 'sn', 32, false));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c->id->uuid, 'amperes' => 5],
        ));

        $this->app->bind(ShardOwnership::class, fn() => new class implements ShardOwnership {
            public function ownedGroupIds(): array { return []; }
            public function ownedChargerIds(): array { return []; }
            public function ownedShardIds(): array { return []; }
        });

        $processed = $this->app->make(OutboxPoller::class)->tick();
        $this->assertSame(0, $processed);
    }
}
