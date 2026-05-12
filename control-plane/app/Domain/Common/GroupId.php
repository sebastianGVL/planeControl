<?php

namespace App\Domain\Common;

use Ramsey\Uuid\Uuid;

final readonly class GroupId
{
    public function __construct(public string $uuid)
    {
        if (!Uuid::isValid($uuid)) {
            throw new \InvalidArgumentException("Invalid GroupId UUID: $uuid");
        }
    }

    public static function generate(): self
    {
        return new self(Uuid::uuid4()->toString());
    }

    public function equals(GroupId $other): bool
    {
        return $this->uuid === $other->uuid;
    }

    public function __toString(): string
    {
        return $this->uuid;
    }
}
