<?php

namespace Tests\Acceptance;

final class S2_PriorityRegardlessOfOrderTest extends AcceptanceTestCase
{
    public function test_priority_wins_regardless_of_order(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'A' => ['external_id' => 'OCPP-S2-A', 'hardware_max' => 32],
            'B' => ['external_id' => 'OCPP-S2-B', 'hardware_max' => 32],
            'C' => ['external_id' => 'OCPP-S2-C', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $aId  = $bootstrap['chargers']['A']['id'];
        $aExt = $bootstrap['chargers']['A']['external_id'];

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'p1', 'type' => 'fixed_cap', 'priority' => 600,
            'params' => ['target_charger_id' => $aId, 'amperes' => 20],
        ]);
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'p2', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $aId, 'amperes' => 10],
        ]);
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'p3', 'type' => 'fixed_cap', 'priority' => 950,
            'params' => ['target_charger_id' => $aId, 'amperes' => 5],
        ]);

        $this->pumpDaemons();

        $callsToA = $this->gatewayCalls($aExt);
        $this->assertNotEmpty($callsToA);
        $latest = end($callsToA);
        $this->assertSame(5, $latest['amperes'],
            'charger A must converge to the highest-priority rule (5A)');

        $rulesList = $this->getJson("/api/v1/rules?group_id=$gid")->json();
        $sources = array_column($rulesList, 'source');
        $this->assertContains('p1', $sources);
        $this->assertContains('p2', $sources);
        $this->assertContains('p3', $sources);
    }
}
