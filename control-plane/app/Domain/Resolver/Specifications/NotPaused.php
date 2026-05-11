<?php

namespace App\Domain\Resolver\Specifications;

use App\Domain\Common\Clock;
use App\Domain\Resolver\RuleSpecification;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStatus;

final class NotPaused implements RuleSpecification
{
    public function isSatisfiedBy(Rule $rule, Clock $clock): bool
    {
        return $rule->status === RuleStatus::Active;
    }
}
