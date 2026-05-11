<?php

namespace App\Domain\Resolver\Specifications;

use App\Domain\Common\Clock;
use App\Domain\Resolver\RuleSpecification;
use App\Domain\Rule\Rule;

final class WithinEffectiveWindow implements RuleSpecification
{
    public function isSatisfiedBy(Rule $rule, Clock $clock): bool
    {
        $now = $clock->now();
        if ($rule->effectiveFrom !== null && $now < $rule->effectiveFrom) return false;
        if ($rule->effectiveUntil !== null && $now >= $rule->effectiveUntil) return false;
        return true;
    }
}
