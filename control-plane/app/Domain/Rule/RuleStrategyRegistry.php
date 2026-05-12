<?php

namespace App\Domain\Rule;

use App\Domain\Rule\Exceptions\UnknownRuleTypeException;

final class RuleStrategyRegistry
{
    /** @var array<string, RuleStrategy> indexed by RuleType::value */
    private array $byType = [];

    /** @param RuleStrategy[] $strategies */
    public function __construct(array $strategies)
    {
        foreach ($strategies as $s) {
            $key = $s->type()->value;
            if (isset($this->byType[$key])) {
                throw new \LogicException("Duplicate strategy registration for type: $key");
            }
            $this->byType[$key] = $s;
        }
    }

    public function for(RuleType $type): RuleStrategy
    {
        if (!isset($this->byType[$type->value])) {
            throw new UnknownRuleTypeException($type);
        }
        return $this->byType[$type->value];
    }

    /** @return RuleStrategy[] */
    public function all(): array
    {
        return array_values($this->byType);
    }
}
