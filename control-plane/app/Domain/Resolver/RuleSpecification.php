<?php

namespace App\Domain\Resolver;

use App\Domain\Common\Clock;
use App\Domain\Rule\Rule;

interface RuleSpecification
{
    public function isSatisfiedBy(Rule $rule, Clock $clock): bool;
}
