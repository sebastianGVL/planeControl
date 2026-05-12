<?php

namespace Tests\Acceptance;

use Carbon\CarbonImmutable;

final class S6_ScheduledCapTest extends AcceptanceTestCase
{
    public function test_scheduled_cap_activates_at_start_and_deactivates_at_end(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'X' => ['external_id' => 'OCPP-S6-X', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $xId = $bootstrap['chargers']['X']['id'];
        $xExt = $bootstrap['chargers']['X']['external_id'];

        $start = CarbonImmutable::now()->addSeconds(2);
        $end   = $start->addSeconds(2);

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'tariff', 'type' => 'scheduled_cap', 'priority' => 500,
            'params' => [
                'target_charger_id' => $xId,
                'periods' => [[
                    'from'    => $start->toIso8601String(),
                    'to'      => $end->toIso8601String(),
                    'amperes' => 5,
                ]],
            ],
        ])->assertStatus(201);

        // Before the period starts: charger should be at hardware max (default).
        $this->pumpAllDaemons();
        $this->assertGatewayReceived($xExt, 32);

        // Wait until inside the period, then pump.
        $sleepUntilInsidePeriod = CarbonImmutable::now()->diffInRealMicroseconds($start, absolute: false);
        if ($sleepUntilInsidePeriod > 0) usleep((int) $sleepUntilInsidePeriod + 100_000);

        $this->pumpAllDaemons();

        // Inside the period: charger should now be at 5A.
        $callsToX = $this->gatewayCalls($xExt);
        $insidePeriodCalls = array_filter($callsToX, fn($c) => $c['amperes'] === 5);
        $this->assertNotEmpty($insidePeriodCalls,
            "expected gateway call at 5A during scheduled period; got: " . json_encode($callsToX));

        // Wait until after the period, then pump.
        $sleepUntilAfterPeriod = CarbonImmutable::now()->diffInRealMicroseconds($end, absolute: false);
        if ($sleepUntilAfterPeriod > 0) usleep((int) $sleepUntilAfterPeriod + 100_000);

        $this->pumpAllDaemons();

        // After the period: charger returns to default (hardware max = 32).
        $callsToX = $this->gatewayCalls($xExt);
        $latest = end($callsToX);
        $this->assertSame(32, $latest['amperes'],
            "expected gateway to return to 32A after scheduled period ends; latest call: " . json_encode($latest));
    }
}
