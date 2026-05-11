<?php

namespace App\Domain\Resolver\Specifications;

use App\Domain\Common\Clock;
use App\Domain\Resolver\RuleSpecification;
use App\Domain\Rule\Rule;

final class NotSuperseded implements RuleSpecification
{
    public function isSatisfiedBy(Rule $rule, Clock $clock): bool
    {
        return $rule->supersededAt === null;
    }
}
