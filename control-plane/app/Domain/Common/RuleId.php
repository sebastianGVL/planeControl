<?php

namespace App\Domain\Common;

use Ramsey\Uuid\Uuid;

final readonly class RuleId
{
    public function __construct(public string $uuid)
    {
        if (!Uuid::isValid($uuid)) {
            throw new \InvalidArgumentException("Invalid RuleId UUID: $uuid");
        }
    }

    public static function generate(): self
    {
        return new self(Uuid::uuid4()->toString());
    }

    public function equals(RuleId $other): bool
    {
        return $this->uuid === $other->uuid;
    }

    public function __toString(): string
    {
        return $this->uuid;
    }
}
