<?php

namespace App\Domain\Group;

use App\Domain\Common\Amperes;
use App\Domain\Common\GroupId;
use Carbon\CarbonImmutable;

final readonly class Group
{
    public function __construct(
        public GroupId $id,
        public string $name,
        public Amperes $maxAmperes,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {}

    public static function new(GroupId $id, string $name, Amperes $maxAmperes, CarbonImmutable $now): self
    {
        return new self($id, $name, $maxAmperes, $now, $now);
    }
}
