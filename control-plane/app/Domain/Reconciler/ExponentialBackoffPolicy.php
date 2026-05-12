<?php

namespace App\Domain\Reconciler;

final class ExponentialBackoffPolicy implements BackoffPolicy
{
    public function __construct(
        private readonly int $startMs = 250,
        private readonly int $capMs = 30_000,
    ) {}

    public function nextDelayMs(int $retryCount): int
    {
        $n = max(1, $retryCount);
        // 250 → 500 → 1000 → 2000 → ... capped at $capMs.
        $delay = $this->startMs * (2 ** ($n - 1));
        return min($delay, $this->capMs);
    }
}
