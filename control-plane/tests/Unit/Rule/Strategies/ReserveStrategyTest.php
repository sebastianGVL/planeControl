<?php

namespace Tests\Unit\Rule\Strategies;

use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\ReserveStrategy;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class ReserveStrategyTest extends TestCase
{
    public function test_type(): void
    {
        $this->assertSame(RuleType::Reserve, (new ReserveStrategy())->type());
    }

    public function test_behaves_like_fixed_cap_for_budget(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $rule = Make::rule($g->id, RuleType::Reserve, 600,
            ['target_charger_id' => $a->id->uuid, 'amperes' => 32]);
        $ctx  = new ResolutionContext($g, [$a->id->uuid => $a]);

        (new ReserveStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(32, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(168, $ctx->remainingBudget());
        $this->assertTrue($ctx->result()->get($a->id)->sourceRuleId?->equals($rule->id));
    }

    public function test_validates_params(): void
    {
        $this->expectException(InvalidRuleParamsException::class);
        (new ReserveStrategy())->validateParams([]);
    }
}
