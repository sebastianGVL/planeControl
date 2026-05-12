<?php

namespace App\Domain\Ocpp;

/**
 * The payload sent to the downstream OCPP gateway for a single set-limit command (§11.1).
 *
 * - `chargerExternalId`: the OCPP serial number of the target charger (the gateway addresses
 *   chargers by their external ID, not our internal UUID).
 * - `amperes`: the desired current limit in amps.
 * - `awaitAck`: when true, the call blocks until the gateway has confirmed the charger applied
 *   the new value (§3.2 confirmation_required flag).
 */
final readonly class SetLimitRequest
{
    public function __construct(
        public string $chargerExternalId,
        public int $amperes,
        public bool $awaitAck,
    ) {}
}
