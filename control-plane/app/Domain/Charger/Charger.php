<?php

namespace App\Domain\Charger;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use Carbon\CarbonImmutable;

final readonly class Charger
{
    public function __construct(
        public ChargerId $id,
        public GroupId $groupId,
        public string $name,
        public string $externalId,
        public Amperes $hardwareMax,
        public bool $confirmationRequired,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {}
}
