<?php

namespace App\Domain\Common;

use Carbon\CarbonImmutable;

interface Clock
{
    public function now(): CarbonImmutable;
}
