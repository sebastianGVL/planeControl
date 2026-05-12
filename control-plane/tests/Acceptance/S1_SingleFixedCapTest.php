<?php

namespace Tests\Acceptance;

final class S1_SingleFixedCapTest extends AcceptanceTestCase
{
    public function test_single_fixed_cap_caps_target_others_at_hardware_max(): void
    {
        $chargerConfigs = [];
        for ($i = 1; $i <= 6; $i++) {
            $chargerConfigs["c$i"] = ['external_id' => "OCPP-S1-$i", 'hardware_max' => 32];
        }
        $bootstrap = $this->bootstrapGroup(200, $chargerConfigs);
        $gid = $bootstrap['groupId'];
        $targetId = $bootstrap['chargers']['c1']['id'];
        $targetExt = $bootstrap['chargers']['c1']['external_id'];

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'fallback', 'type' => 'even_split', 'priority' => 0, 'params' => [],
        ])->assertStatus(201);

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'safety', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $targetId, 'amperes' => 10],
        ])->assertStatus(201);

        $this->pumpDaemons();

        $this->assertGatewayReceived($targetExt, 10);

        for ($i = 2; $i <= 6; $i++) {
            $this->assertGatewayReceived("OCPP-S1-$i", 32);
        }
    }
}
