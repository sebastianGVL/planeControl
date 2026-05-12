<?php

namespace Tests\Acceptance;

use Illuminate\Support\Facades\DB;

final class S3_SupersedeOnCreateTest extends AcceptanceTestCase
{
    public function test_supersede_on_create_swaps_active_rule(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'X' => ['external_id' => 'OCPP-S3-X', 'hardware_max' => 32],
        ]);
        $gid  = $bootstrap['groupId'];
        $xId  = $bootstrap['chargers']['X']['id'];
        $xExt = $bootstrap['chargers']['X']['external_id'];

        $firstId = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'partner-x', 'type' => 'fixed_cap', 'priority' => 500,
            'params' => ['target_charger_id' => $xId, 'amperes' => 15],
        ])->json('id');

        $this->pumpDaemons();
        $this->assertGatewayReceived($xExt, 15);

        $secondId = $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'partner-x', 'type' => 'fixed_cap', 'priority' => 500,
            'params' => ['target_charger_id' => $xId, 'amperes' => 8],
        ])->json('id');

        $this->pumpDaemons();

        $callsToX = $this->gatewayCalls($xExt);
        $latest = end($callsToX);
        $this->assertSame(8, $latest['amperes']);

        $first  = DB::table('rules')->where('id', $firstId)->first();
        $second = DB::table('rules')->where('id', $secondId)->first();
        $this->assertNotNull($first->superseded_at);
        $this->assertNull($second->superseded_at);

        $activeForSource = DB::table('rules')
            ->where('group_id', $gid)->where('source', 'partner-x')
            ->whereNull('superseded_at')
            ->count();
        $this->assertSame(1, $activeForSource);
    }
}
