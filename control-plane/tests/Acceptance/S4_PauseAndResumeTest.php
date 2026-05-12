<?php

namespace Tests\Acceptance;

final class S4_PauseAndResumeTest extends AcceptanceTestCase
{
    public function test_pause_falls_back_then_resume_restores(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'c1' => ['external_id' => 'OCPP-S4-1', 'hardware_max' => 32],
            'c2' => ['external_id' => 'OCPP-S4-2', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $c1Id  = $bootstrap['chargers']['c1']['id'];
        $c1Ext = $bootstrap['chargers']['c1']['external_id'];

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'fallback', 'type' => 'even_split', 'priority' => 0, 'params' => [],
        ]);

        $capRuleId = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'safety', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $c1Id, 'amperes' => 10],
        ])->json('id');

        $this->pumpDaemons();
        $this->assertGatewayReceived($c1Ext, 10);

        $this->postJson("/api/v1/rules/$capRuleId/pause", ['by' => 'ops', 'reason' => 'test'])
            ->assertStatus(200);

        $this->pumpDaemons();

        $callsToC1 = $this->gatewayCalls($c1Ext);
        $latest = end($callsToC1);
        $this->assertSame(32, $latest['amperes'], 'paused rule → even-split fallback at hw_max');

        $this->postJson("/api/v1/rules/$capRuleId/resume")->assertStatus(200);
        $this->pumpDaemons();

        $callsToC1 = $this->gatewayCalls($c1Ext);
        $latest = end($callsToC1);
        $this->assertSame(10, $latest['amperes'], 'resumed → back to capped value');
    }
}
