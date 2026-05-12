<?php

namespace App\Services;

final class LatencyProfile
{
    public function __construct(
        private readonly int $fireAndForgetMs,
        private readonly int $awaitAckMinMs,
        private readonly int $awaitAckMaxMs,
    ) {}

    public function pickDuration(bool $awaitAck): int
    {
        if (!$awaitAck) return $this->fireAndForgetMs;
        if ($this->awaitAckMinMs >= $this->awaitAckMaxMs) return $this->awaitAckMinMs;
        return random_int($this->awaitAckMinMs, $this->awaitAckMaxMs);
    }
}
