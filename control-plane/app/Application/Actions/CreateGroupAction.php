<?php

namespace App\Application\Actions;

use App\Application\Actions\Inputs\CreateGroupInput;
use App\Domain\Common\Amperes;
use App\Domain\Common\Clock;
use App\Domain\Common\GroupId;
use App\Domain\Group\Group;
use App\Domain\Group\GroupRepository;

final readonly class CreateGroupAction
{
    public function __construct(
        private GroupRepository $groups,
        private Clock $clock,
    ) {}

    public function execute(CreateGroupInput $in): Group
    {
        $now = $this->clock->now();
        $group = Group::new(
            id: GroupId::generate(),
            name: $in->name,
            maxAmperes: new Amperes($in->maxAmperes),
            now: $now,
        );
        $this->groups->save($group);
        return $group;
    }
}
