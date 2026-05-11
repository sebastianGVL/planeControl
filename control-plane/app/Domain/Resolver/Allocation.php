<?php

namespace App\Domain\Resolver;

use App\Domain\Common\Amperes;
use App\Domain\Common\RuleId;

final readonly class Allocation
{
    public function __construct(
        public Amperes $amperes,
        public ?RuleId $sourceRuleId,
    ) {}

    public function equals(Allocation $other): bool
    {
        if (!$this->amperes->equals($other->amperes)) return false;
        if ($this->sourceRuleId === null && $other->sourceRuleId === null) return true;
        if ($this->sourceRuleId === null || $other->sourceRuleId === null) return false;
        return $this->sourceRuleId->equals($other->sourceRuleId);
    }
}
