<?php

namespace Tests\Unit\Reconciler;

use App\Domain\Reconciler\ExponentialBackoffPolicy;
use PHPUnit\Framework\TestCase;

final class ExponentialBackoffPolicyTest extends TestCase
{
    public function test_first_failure_returns_start_delay(): void
    {
        $policy = new ExponentialBackoffPolicy(startMs: 250, capMs: 30_000);
        $this->assertSame(250, $policy->nextDelayMs(1));
    }

    public function test_doubles_each_failure_until_cap(): void
    {
        $policy = new ExponentialBackoffPolicy(startMs: 250, capMs: 30_000);
        $this->assertSame(500,    $policy->nextDelayMs(2));
        $this->assertSame(1_000,  $policy->nextDelayMs(3));
        $this->assertSame(2_000,  $policy->nextDelayMs(4));
        $this->assertSame(4_000,  $policy->nextDelayMs(5));
        $this->assertSame(8_000,  $policy->nextDelayMs(6));
        $this->assertSame(16_000, $policy->nextDelayMs(7));
        $this->assertSame(30_000, $policy->nextDelayMs(8));    // capped (32000 > 30000)
        $this->assertSame(30_000, $policy->nextDelayMs(20));   // still capped
    }

    public function test_zero_or_negative_retry_count_is_treated_as_one(): void
    {
        // Defensive: callers may pass retry_count from the DB which could be 0 on first attempt.
        $policy = new ExponentialBackoffPolicy(startMs: 250, capMs: 30_000);
        $this->assertSame(250, $policy->nextDelayMs(0));
        $this->assertSame(250, $policy->nextDelayMs(-1));
    }
}
