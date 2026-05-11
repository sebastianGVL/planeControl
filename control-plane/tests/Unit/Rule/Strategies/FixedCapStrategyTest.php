<?php

namespace Tests\Unit\Rule\Strategies;

use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\FixedCapStrategy;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class FixedCapStrategyTest extends TestCase
{
    public function test_type(): void
    {
        $this->assertSame(RuleType::FixedCap, (new FixedCapStrategy())->type());
    }

    public function test_validates_params_requires_target_and_amperes(): void
    {
        $s = new FixedCapStrategy();
        $this->expectException(InvalidRuleParamsException::class);
        $s->validateParams([]);
    }

    public function test_claims_target_and_consumes_budget(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $rule = Make::rule($g->id, RuleType::FixedCap, priority: 800,
            params: ['target_charger_id' => $a->id->uuid, 'amperes' => 20]);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        (new FixedCapStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(20, $ctx->result()->get($a->id)->amperes->value);
        $this->assertTrue($ctx->result()->get($a->id)->sourceRuleId?->equals($rule->id));
        $this->assertTrue($ctx->isClaimed($a->id));
        $this->assertSame(180, $ctx->remainingBudget());
    }

    public function test_clamps_to_hardware_max(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, hwMax: 16);
        $rule = Make::rule($g->id, RuleType::FixedCap, 800,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 50]);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        (new FixedCapStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(16, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(184, $ctx->remainingBudget());
    }

    public function test_clamps_to_remaining_budget(): void
    {
        $g    = Make::group(maxAmperes: 5);
        $a    = Make::charger($g->id, hwMax: 32);
        $rule = Make::rule($g->id, RuleType::FixedCap, 800,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 20]);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        (new FixedCapStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(5, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(0, $ctx->remainingBudget());
    }

    public function test_skips_when_target_already_claimed(): void
    {
        // §5.3: "if the target charger is not already claimed". First-claim-wins.
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);
        $ctx->claim($a->id, 0, null, consumesBudget: false);  // pretend Exclude claimed first

        $rule = Make::rule($g->id, RuleType::FixedCap, 800,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 20]);

        (new FixedCapStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(0, $ctx->result()->get($a->id)->amperes->value);  // unchanged
        $this->assertSame(200, $ctx->remainingBudget());                    // unchanged
    }

    public function test_target_unknown_to_group_is_skipped(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        $rule = Make::rule($g->id, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 5]);

        (new FixedCapStrategy())->evaluate($rule, $ctx, new FakeClock());

        // unchanged
        $this->assertSame(32, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(200, $ctx->remainingBudget());
    }

    public function test_no_time_boundaries(): void
    {
        $rule = Make::rule(Make::group(100)->id, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 1]);
        $this->assertSame([], iterator_to_array((function () use ($rule) {
            foreach ((new FixedCapStrategy())->timeBoundaries($rule) as $b) yield $b;
        })()));
    }
}
