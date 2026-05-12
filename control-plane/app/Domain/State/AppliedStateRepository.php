<?php

namespace App\Domain\State;

use App\Domain\Common\ChargerId;
use Carbon\CarbonImmutable;

interface AppliedStateRepository
{
    public function forCharger(ChargerId $id): AppliedStateRow;        // returns synthetic "never applied" row if absent

    public function markApplied(ChargerId $id, int $amperes, CarbonImmutable $when): void;

    public function markFailed(ChargerId $id, string $error, CarbonImmutable $when): void;
}
