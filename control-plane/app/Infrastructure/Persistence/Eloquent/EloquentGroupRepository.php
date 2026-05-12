<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\Amperes;
use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Domain\Group\GroupNotFoundException;
use App\Domain\Group\GroupRepository;
use App\Infrastructure\Persistence\Eloquent\Models\GroupModel;
use Carbon\CarbonImmutable;

final class EloquentGroupRepository implements GroupRepository
{
    public function get(GroupId $id): Group
    {
        $row = GroupModel::query()->find($id->uuid);
        if ($row === null) {
            throw new GroupNotFoundException("Group not found: {$id->uuid}");
        }
        return $this->toDomain($row);
    }

    public function save(Group $g): void
    {
        GroupModel::query()->updateOrInsert(
            ['id' => $g->id->uuid],
            [
                'name'        => $g->name,
                'max_amperes' => $g->maxAmperes->value,
                'created_at'  => $g->createdAt,
                'updated_at'  => $g->updatedAt,
            ],
        );
    }

    public function delete(GroupId $id): void
    {
        // §3.1 cascadeOnDelete on chargers FK ensures children go too.
        GroupModel::query()->whereKey($id->uuid)->delete();
    }

    private function toDomain(GroupModel $r): Group
    {
        return new Group(
            id: new GroupId($r->id),
            name: $r->name,
            maxAmperes: new Amperes((int) $r->max_amperes),
            createdAt: CarbonImmutable::parse($r->created_at),
            updatedAt: CarbonImmutable::parse($r->updated_at),
        );
    }
}
