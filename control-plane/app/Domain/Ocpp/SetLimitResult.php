<?php

namespace App\Domain\Ocpp;

/**
 * Returned from a successful gateway call (§11.1).
 *
 * - `confirmedAmperes`: when `awaitAck` was true, the gateway echoes back the value actually
 *   applied to the charger (may differ slightly from requested due to charger constraints).
 *   When `awaitAck` was false the gateway returns the requested value optimistically.
 * - `durationMs`: round-trip duration as measured by the gateway. Useful for metrics.
 */
final readonly class SetLimitResult
{
    public function __construct(
        public int $confirmedAmperes,
        public int $durationMs,
    ) {}
}
