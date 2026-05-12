<?php

namespace Tests\Unit\Common;

use App\Domain\Common\SystemClock;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class SystemClockTest extends TestCase
{
    public function test_now_returns_carbon_immutable_close_to_real_time(): void
    {
        $clock = new SystemClock();
        $before = microtime(true);
        $now    = $clock->now();
        $after  = microtime(true);

        $this->assertInstanceOf(CarbonImmutable::class, $now);
        $this->assertGreaterThanOrEqual($before, $now->getTimestamp() + $now->micro / 1_000_000);
        $this->assertLessThanOrEqual($after, $now->getTimestamp() + $now->micro / 1_000_000);
    }
}
