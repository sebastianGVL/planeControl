<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Charger\Charger;
use App\Domain\Charger\ChargerNotFoundException;
use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Infrastructure\Persistence\Eloquent\Models\ChargerModel;
use Carbon\CarbonImmutable;

final class EloquentChargerRepository implements ChargerRepository
{
    public function byId(ChargerId $id): Charger
    {
        $row = ChargerModel::query()->find($id->uuid);
        if ($row === null) {
            throw new ChargerNotFoundException("Charger not found: {$id->uuid}");
        }
        return $this->toDomain($row);
    }

    public function forGroup(GroupId $groupId): array
    {
        $rows = ChargerModel::query()->where('group_id', $groupId->uuid)->get();
        $out = [];
        foreach ($rows as $r) {
            $domain = $this->toDomain($r);
            $out[$domain->id->uuid] = $domain;
        }
        return $out;
    }

    public function save(Charger $c): void
    {
        ChargerModel::query()->updateOrInsert(
            ['id' => $c->id->uuid],
            [
                'group_id'              => $c->groupId->uuid,
                'name'                  => $c->name,
                'external_id'           => $c->externalId,
                'hardware_max_amperes'  => $c->hardwareMax->value,
                'confirmation_required' => $c->confirmationRequired,
                'created_at'            => $c->createdAt,
                'updated_at'            => $c->updatedAt,
            ],
        );
    }

    private function toDomain(ChargerModel $r): Charger
    {
        return new Charger(
            id: new ChargerId($r->id),
            groupId: new GroupId($r->group_id),
            name: $r->name,
            externalId: $r->external_id,
            hardwareMax: new Amperes((int) $r->hardware_max_amperes),
            confirmationRequired: (bool) $r->confirmation_required,
            createdAt: CarbonImmutable::parse($r->created_at),
            updatedAt: CarbonImmutable::parse($r->updated_at),
        );
    }
}
