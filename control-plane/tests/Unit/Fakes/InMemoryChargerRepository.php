<?php

namespace App\Tests\Fakes;

use App\Domain\Charger\Charger;
use App\Domain\Charger\ChargerNotFoundException;
use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;

final class InMemoryChargerRepository implements ChargerRepository
{
    /** @var array<string, Charger> chargerId.uuid => Charger */
    private array $byId = [];

    public function byId(ChargerId $id): Charger
    {
        if (!isset($this->byId[$id->uuid])) {
            throw new ChargerNotFoundException("Charger not found: {$id->uuid}");
        }
        return $this->byId[$id->uuid];
    }

    public function forGroup(GroupId $groupId): array
    {
        $out = [];
        foreach ($this->byId as $c) {
            if ($c->groupId->equals($groupId)) $out[$c->id->uuid] = $c;
        }
        return $out;
    }

    public function save(Charger $c): void { $this->byId[$c->id->uuid] = $c; }
}
