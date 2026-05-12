<?php

namespace Tests\Acceptance;

use Carbon\CarbonImmutable;

final class S7_RuleExpiryTest extends AcceptanceTestCase
{
    public function test_time_bounded_rule_expires_via_scheduler_without_external_signal(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'Y' => ['external_id' => 'OCPP-S7-Y', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $yId = $bootstrap['chargers']['Y']['id'];
        $yExt = $bootstrap['chargers']['Y']['external_id'];

        $expiresAt = CarbonImmutable::now()->addSeconds(2);

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'partner', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $yId, 'amperes' => 12],
            'effective_until' => $expiresAt->toIso8601String(),
        ])->assertStatus(201);

        // Before expiry: charger at 12A.
        $this->pumpAllDaemons();
        $this->assertGatewayReceived($yExt, 12);

        // Wait past the expiry, then pump (NO new HTTP call or rule operation).
        $sleepPastExpiry = CarbonImmutable::now()->diffInRealMicroseconds($expiresAt, absolute: false);
        if ($sleepPastExpiry > 0) usleep((int) $sleepPastExpiry + 200_000);

        // The scheduler must fire the expiry wake-up on its own — no rule update, no API call.
        $this->pumpAllDaemons();

        // Charger should now be at hardware max again (default after rule expires).
        $callsToY = $this->gatewayCalls($yExt);
        $latest = end($callsToY);
        $this->assertSame(32, $latest['amperes'],
            "expected charger Y to return to 32A after rule expiry; latest call: " . json_encode($latest));
    }
}
