<?php

namespace App\Application\Actions;

use App\Application\Actions\Inputs\CreateChargerInput;
use App\Domain\Charger\Charger;
use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\Clock;
use App\Domain\Common\GroupId;
use App\Domain\Group\GroupRepository;

final readonly class CreateChargerAction
{
    public function __construct(
        private GroupRepository $groups,
        private ChargerRepository $chargers,
        private Clock $clock,
    ) {}

    public function execute(CreateChargerInput $in): Charger
    {
        $groupId = new GroupId($in->groupId);
        // Throws GroupNotFoundException if the group does not exist.
        $this->groups->get($groupId);

        $now = $this->clock->now();
        $charger = new Charger(
            id: ChargerId::generate(),
            groupId: $groupId,
            name: $in->name,
            externalId: $in->externalId,
            hardwareMax: new Amperes($in->hardwareMaxAmperes),
            confirmationRequired: $in->confirmationRequired,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->chargers->save($charger);
        return $charger;
    }
}
