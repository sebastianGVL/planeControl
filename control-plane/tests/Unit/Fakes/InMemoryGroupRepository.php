<?php

namespace App\Tests\Fakes;

use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Domain\Group\GroupNotFoundException;
use App\Domain\Group\GroupRepository;

final class InMemoryGroupRepository implements GroupRepository
{
    /** @var array<string, Group> */
    private array $byId = [];

    public function get(GroupId $id): Group
    {
        if (!isset($this->byId[$id->uuid])) {
            throw new GroupNotFoundException("Group not found: {$id->uuid}");
        }
        return $this->byId[$id->uuid];
    }

    public function save(Group $g): void { $this->byId[$g->id->uuid] = $g; }

    public function delete(GroupId $id): void { unset($this->byId[$id->uuid]); }
}
