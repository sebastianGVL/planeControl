<?php

namespace App\Domain\Rule\Exceptions;

final class InvalidRuleParamsException extends \DomainException
{
    /** @param array<string, string> $fieldErrors field name -> message */
    public function __construct(string $message, public readonly array $fieldErrors = [])
    {
        parent::__construct($message);
    }
}
