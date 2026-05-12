<?php

namespace App\Domain\Reconciler;

interface BackoffPolicy
{
    /** @param int $retryCount 1-indexed: 1 = first failure, 2 = second, ... */
    public function nextDelayMs(int $retryCount): int;
}
