<?php

namespace App\Domain\Group;

use App\Domain\Common\GroupId;

interface GroupRepository
{
    public function get(GroupId $id): Group;            // throws GroupNotFoundException
    public function save(Group $group): void;
    public function delete(GroupId $id): void;          // cascades per §3.1
}
