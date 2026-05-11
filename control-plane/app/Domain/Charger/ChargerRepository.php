<?php

namespace App\Domain\Charger;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;

interface ChargerRepository
{
    public function byId(ChargerId $id): Charger;
    /** @return Charger[] keyed by ChargerId::uuid */
    public function forGroup(GroupId $groupId): array;
    public function save(Charger $c): void;
}
