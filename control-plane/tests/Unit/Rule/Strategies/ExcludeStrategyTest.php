<?php

namespace Tests\Unit\Rule\Strategies;

use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\ExcludeStrategy;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class ExcludeStrategyTest extends TestCase
{
    public function test_type(): void
    {
        $this->assertSame(RuleType::Exclude, (new ExcludeStrategy())->type());
    }

    public function test_zeroes_target_and_does_not_consume_budget(): void
    {
        // §S5 — "Exclude does not consume budget"
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $rule = Make::rule($g->id, RuleType::Exclude, 950, ['target_charger_id' => $a->id->uuid]);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        (new ExcludeStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(0, $ctx->result()->get($a->id)->amperes->value);
        $this->assertTrue($ctx->isClaimed($a->id));
        $this->assertSame(200, $ctx->remainingBudget());
        $this->assertTrue($ctx->result()->get($a->id)->sourceRuleId?->equals($rule->id));
    }

    public function test_skips_when_target_already_claimed(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);
        $ctx->claim($a->id, 10, null, consumesBudget: true);

        $rule = Make::rule($g->id, RuleType::Exclude, 950, ['target_charger_id' => $a->id->uuid]);
        (new ExcludeStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(10, $ctx->result()->get($a->id)->amperes->value);  // unchanged
    }

    public function test_validates_params_requires_target(): void
    {
        $this->expectException(InvalidRuleParamsException::class);
        (new ExcludeStrategy())->validateParams([]);
    }
}
