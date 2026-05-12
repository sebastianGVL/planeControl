<?php

namespace App\Domain\Common;

use App\Domain\Common\Exceptions\InvalidAmperesException;

final readonly class Amperes
{
    public function __construct(public int $value)
    {
        if ($value < 0) {
            throw new InvalidAmperesException("Amperes must be non-negative, got: $value");
        }
    }

    public function min(Amperes $other): Amperes
    {
        return $this->value <= $other->value ? $this : $other;
    }

    public function isZero(): bool
    {
        return $this->value === 0;
    }

    public function equals(Amperes $other): bool
    {
        return $this->value === $other->value;
    }
}
