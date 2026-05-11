<?php

namespace App\Domain\Common;

use Ramsey\Uuid\Uuid;

final readonly class ChargerId
{
    public function __construct(public string $uuid)
    {
        if (!Uuid::isValid($uuid)) {
            throw new \InvalidArgumentException("Invalid ChargerId UUID: $uuid");
        }
    }

    public static function generate(): self
    {
        return new self(Uuid::uuid4()->toString());
    }

    public function equals(ChargerId $other): bool
    {
        return $this->uuid === $other->uuid;
    }

    public function __toString(): string
    {
        return $this->uuid;
    }
}
