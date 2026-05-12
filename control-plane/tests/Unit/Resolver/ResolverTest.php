<?php

namespace Tests\Unit\Resolver;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Domain\Resolver\EligibilityFilter;
use App\Domain\Resolver\Resolver;
use App\Domain\Resolver\Specifications\NotPaused;
use App\Domain\Resolver\Specifications\NotSuperseded;
use App\Domain\Resolver\Specifications\WithinEffectiveWindow;
use App\Domain\Rule\RuleStrategyRegistry;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\EvenSplitStrategy;
use App\Domain\Rule\Strategies\ExcludeStrategy;
use App\Domain\Rule\Strategies\FixedCapStrategy;
use App\Domain\Rule\Strategies\ReserveStrategy;
use App\Domain\Rule\Strategies\ScheduledCapStrategy;
use App\Tests\Fakes\InMemoryChargerRepository;
use App\Tests\Fakes\InMemoryGroupRepository;
use App\Tests\Fakes\InMemoryRuleRepository;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class ResolverTest extends TestCase
{
    private InMemoryGroupRepository $groups;
    private InMemoryChargerRepository $chargers;
    private InMemoryRuleRepository $rules;
    private Resolver $resolver;
    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->groups   = new InMemoryGroupRepository();
        $this->chargers = new InMemoryChargerRepository();
        $this->rules    = new InMemoryRuleRepository();
        $this->clock    = new FakeClock();

        $registry = new RuleStrategyRegistry([
            new FixedCapStrategy(), new EvenSplitStrategy(),
            new ExcludeStrategy(),  new ReserveStrategy(), new ScheduledCapStrategy(),
        ]);
        $filter = new EligibilityFilter([new NotPaused(), new NotSuperseded(), new WithinEffectiveWindow()]);
        $this->resolver = new Resolver($this->rules, $this->chargers, $this->groups, $filter, $registry, $this->clock);
    }

    public function test_worked_example_section_5_4_reproduces_expected_result(): void
    {
        // §5.4: budget 200A, 3 chargers (32A hwmax each).
        // R1 fixedCap A=0 priority 950 (safety)
        // R2 fixedCap B=20 priority 800 (override)
        // R3 fixedCap A=32 priority 600 (partner — should LOSE due to first-claim-wins)
        // R4 evenSplit  priority 0
        // Expected: A=0 (R1), B=20 (R2), C=32 (R4). Unused budget 148.

        $gid = GroupId::generate();
        $this->groups->save(Group::new($gid, 'g', new Amperes(200), CarbonImmutable::now()));

        $a = Make::charger($gid, hwMax: 32, id: ChargerId::generate());
        $b = Make::charger($gid, hwMax: 32, id: ChargerId::generate());
        $c = Make::charger($gid, hwMax: 32, id: ChargerId::generate());
        $this->chargers->save($a);
        $this->chargers->save($b);
        $this->chargers->save($c);

        $t0 = CarbonImmutable::parse('2026-01-01T00:00:00+00:00');

        $r1 = Make::rule($gid, RuleType::FixedCap, 950,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 0], source: 'safety', now: $t0);
        $r2 = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => $b->id->uuid, 'amperes' => 20], source: 'override', now: $t0->addSecond());
        $r3 = Make::rule($gid, RuleType::FixedCap, 600,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 32], source: 'partner', now: $t0->addSeconds(2));
        $r4 = Make::rule($gid, RuleType::EvenSplit, 0, [], source: 'fallback', now: $t0->addSeconds(3));

        $this->rules->supersedeAndInsert($r1);
        $this->rules->supersedeAndInsert($r2);
        $this->rules->supersedeAndInsert($r3);
        $this->rules->supersedeAndInsert($r4);

        $result = $this->resolver->resolve($gid);

        $this->assertSame(0,  $result->get($a->id)->amperes->value);
        $this->assertSame(20, $result->get($b->id)->amperes->value);
        $this->assertSame(32, $result->get($c->id)->amperes->value);

        $this->assertTrue($result->get($a->id)->sourceRuleId?->equals($r1->id),
            'A must be attributed to safety rule R1');
        $this->assertTrue($result->get($b->id)->sourceRuleId?->equals($r2->id),
            'B must be attributed to override rule R2');
        $this->assertTrue($result->get($c->id)->sourceRuleId?->equals($r4->id),
            'C must be attributed to even-split fallback R4');
    }

    public function test_empty_group_yields_no_allocations(): void
    {
        $gid = GroupId::generate();
        $this->groups->save(Group::new($gid, 'g', new Amperes(100), CarbonImmutable::now()));
        $this->assertSame([], $this->resolver->resolve($gid)->all());
    }

    public function test_no_rules_means_every_charger_at_hardware_max(): void
    {
        $gid = GroupId::generate();
        $this->groups->save(Group::new($gid, 'g', new Amperes(100), CarbonImmutable::now()));
        $a = Make::charger($gid, 16);
        $b = Make::charger($gid, 20);
        $this->chargers->save($a);
        $this->chargers->save($b);

        $result = $this->resolver->resolve($gid);
        $this->assertSame(16, $result->get($a->id)->amperes->value);
        $this->assertSame(20, $result->get($b->id)->amperes->value);
        $this->assertNull($result->get($a->id)->sourceRuleId);
    }

    public function test_tied_priorities_newest_first(): void
    {
        $gid = GroupId::generate();
        $this->groups->save(Group::new($gid, 'g', new Amperes(100), CarbonImmutable::now()));
        $a = Make::charger($gid, 32);
        $this->chargers->save($a);

        $t0 = CarbonImmutable::parse('2026-01-01T00:00:00+00:00');
        $older = Make::rule($gid, RuleType::FixedCap, 500,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 10], source: 'p1', now: $t0);
        $newer = Make::rule($gid, RuleType::FixedCap, 500,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 25], source: 'p2', now: $t0->addSeconds(10));

        $this->rules->supersedeAndInsert($older);
        $this->rules->supersedeAndInsert($newer);

        $result = $this->resolver->resolve($gid);
        $this->assertSame(25, $result->get($a->id)->amperes->value,
            'Tied priority — newer rule wins per §5.3');
    }

    public function test_paused_rule_does_not_apply(): void
    {
        $gid = GroupId::generate();
        $this->groups->save(Group::new($gid, 'g', new Amperes(100), CarbonImmutable::now()));
        $a = Make::charger($gid, 32);
        $this->chargers->save($a);

        $rule = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 5],
            status: \App\Domain\Rule\RuleStatus::Paused);
        $this->rules->supersedeAndInsert($rule);

        $this->assertSame(32, $this->resolver->resolve($gid)->get($a->id)->amperes->value);
    }
}
