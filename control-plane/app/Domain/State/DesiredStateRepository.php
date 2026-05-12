<?php

namespace App\Domain\State;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Resolver\DesiredStateMap;

interface DesiredStateRepository
{
    public function forCharger(ChargerId $id): ?DesiredStateRow;

    /** @return array<string, DesiredStateRow> keyed by ChargerId::uuid */
    public function forGroup(GroupId $g): array;

    /** Overwrite desired_state rows for every charger in the map. */
    public function writeAll(GroupId $g, DesiredStateMap $map): void;
}
