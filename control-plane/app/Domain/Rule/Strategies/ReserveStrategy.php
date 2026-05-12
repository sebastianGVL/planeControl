<?php

namespace App\Domain\Rule\Strategies;

use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStrategy;
use App\Domain\Rule\RuleType;

final class ReserveStrategy implements RuleStrategy
{
    public function __construct(private readonly FixedCapStrategy $fixed = new FixedCapStrategy()) {}

    public function type(): RuleType { return RuleType::Reserve; }

    // §4.4: same params + claim semantics as fixed_cap; kept distinct for audit.
    public function validateParams(array $params): array
    {
        return $this->fixed->validateParams($params);
    }

    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void
    {
        $this->fixed->evaluate($rule, $ctx, $clock);
    }

    public function timeBoundaries(Rule $rule): iterable
    {
        return $this->fixed->timeBoundaries($rule);
    }
}
