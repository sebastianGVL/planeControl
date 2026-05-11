<?php

namespace Tests\Unit\Rule;

use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\UnknownRuleTypeException;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStrategy;
use App\Domain\Rule\RuleStrategyRegistry;
use App\Domain\Rule\RuleType;
use PHPUnit\Framework\TestCase;

final class RuleStrategyRegistryTest extends TestCase
{
    public function test_returns_registered_strategy(): void
    {
        $s = $this->stubStrategy(RuleType::FixedCap);
        $r = new RuleStrategyRegistry([$s]);
        $this->assertSame($s, $r->for(RuleType::FixedCap));
    }

    public function test_throws_when_no_strategy_registered(): void
    {
        $r = new RuleStrategyRegistry([]);
        $this->expectException(UnknownRuleTypeException::class);
        $r->for(RuleType::FixedCap);
    }

    public function test_rejects_duplicate_registration(): void
    {
        $a = $this->stubStrategy(RuleType::FixedCap);
        $b = $this->stubStrategy(RuleType::FixedCap);
        $this->expectException(\LogicException::class);
        new RuleStrategyRegistry([$a, $b]);
    }

    private function stubStrategy(RuleType $type): RuleStrategy
    {
        return new class($type) implements RuleStrategy {
            public function __construct(private readonly RuleType $t) {}
            public function type(): RuleType { return $this->t; }
            public function validateParams(array $params): array { return $params; }
            public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void {}
            public function timeBoundaries(Rule $rule): iterable { return []; }
        };
    }
}
