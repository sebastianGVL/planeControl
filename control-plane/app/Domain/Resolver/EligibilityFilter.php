<?php

namespace App\Domain\Resolver;

use App\Domain\Common\Clock;
use App\Domain\Rule\Rule;

final class EligibilityFilter
{
    /** @param RuleSpecification[] $specs */
    public function __construct(private readonly array $specs) {}

    /**
     * @param iterable<Rule> $rules
     * @return Rule[]
     */
    public function filter(iterable $rules, Clock $clock): array
    {
        $out = [];
        foreach ($rules as $rule) {
            foreach ($this->specs as $spec) {
                if (!$spec->isSatisfiedBy($rule, $clock)) continue 2;
            }
            $out[] = $rule;
        }
        return $out;
    }
}
