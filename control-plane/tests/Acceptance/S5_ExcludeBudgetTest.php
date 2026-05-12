<?php

namespace Tests\Acceptance;

final class S5_ExcludeBudgetTest extends AcceptanceTestCase
{
    public function test_exclude_does_not_consume_budget(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'A' => ['external_id' => 'OCPP-S5-A', 'hardware_max' => 32],
            'B' => ['external_id' => 'OCPP-S5-B', 'hardware_max' => 32],
            'C' => ['external_id' => 'OCPP-S5-C', 'hardware_max' => 32],
            'D' => ['external_id' => 'OCPP-S5-D', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'fallback', 'type' => 'even_split', 'priority' => 0, 'params' => [],
        ]);
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'maintenance', 'type' => 'exclude', 'priority' => 800,
            'params' => ['target_charger_id' => $bootstrap['chargers']['D']['id']],
        ]);

        $this->pumpDaemons();

        $this->assertGatewayReceived('OCPP-S5-D', 0);
        foreach (['A', 'B', 'C'] as $name) {
            $this->assertGatewayReceived("OCPP-S5-$name", 32);
        }
    }
}
