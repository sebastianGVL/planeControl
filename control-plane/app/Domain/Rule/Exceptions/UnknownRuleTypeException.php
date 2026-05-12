<?php

namespace App\Domain\Rule\Exceptions;

use App\Domain\Rule\RuleType;

final class UnknownRuleTypeException extends \DomainException
{
    public function __construct(public readonly RuleType $type)
    {
        parent::__construct("No strategy registered for rule type: {$type->value}");
    }
}
