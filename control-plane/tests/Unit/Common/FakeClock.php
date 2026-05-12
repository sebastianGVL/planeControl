<?php

namespace Tests\Unit\Common;

use App\Domain\Common\Clock;
use Carbon\CarbonImmutable;

final class FakeClock implements Clock
{
    private CarbonImmutable $now;

    public function __construct(string|CarbonImmutable $initialTime = '2026-05-11T12:00:00+00:00')
    {
        $this->now = $initialTime instanceof CarbonImmutable
            ? $initialTime
            : CarbonImmutable::parse($initialTime);
    }

    public function now(): CarbonImmutable
    {
        return $this->now;
    }

    public function set(string|CarbonImmutable $when): void
    {
        $this->now = $when instanceof CarbonImmutable ? $when : CarbonImmutable::parse($when);
    }

    public function advance(string $interval): void
    {
        $this->now = $this->now->add($interval);
    }
}
