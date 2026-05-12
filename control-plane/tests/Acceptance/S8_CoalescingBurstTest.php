<?php

namespace Tests\Acceptance;

final class S8_CoalescingBurstTest extends AcceptanceTestCase
{
    public function test_burst_of_50_writes_results_in_few_gateway_calls_with_final_value(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'X' => ['external_id' => 'OCPP-S8-X', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $xId = $bootstrap['chargers']['X']['id'];

        for ($i = 1; $i <= 50; $i++) {
            $this->postJson("/api/v1/groups/$gid/rules", [
                'source' => 'partner-x', 'type' => 'fixed_cap', 'priority' => 800,
                'params' => ['target_charger_id' => $xId, 'amperes' => $i],
            ])->assertStatus(201);
        }
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'partner-x', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $xId, 'amperes' => 17],
        ])->assertStatus(201);

        $this->pumpDaemons();

        $calls = $this->gatewayCalls('OCPP-S8-X');
        $this->assertLessThanOrEqual(5, count($calls),
            "§S8: expected ≤5 gateway calls after burst, got " . count($calls));

        $latest = end($calls);
        $this->assertSame(17, $latest['amperes']);
    }
}
