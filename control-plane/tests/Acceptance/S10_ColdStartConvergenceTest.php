<?php

namespace Tests\Acceptance;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

final class S10_ColdStartConvergenceTest extends AcceptanceTestCase
{
    public function test_cold_start_re_enqueues_chargers_and_corrects_drift(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'Z' => ['external_id' => 'OCPP-S10-Z', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $zId = $bootstrap['chargers']['Z']['id'];
        $zExt = $bootstrap['chargers']['Z']['external_id'];

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'src', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $zId, 'amperes' => 11],
        ])->assertStatus(201);

        // Initial pump: applied_state should now equal desired = 11.
        $this->pumpAllDaemons();
        $this->assertGatewayReceived($zExt, 11);

        // Simulate a "while stopped" event: corrupt applied_state to a wrong value
        // and truncate the work queue (simulating lost in-memory work on restart).
        DB::table('applied_states')->where('charger_id', $zId)->update([
            'amperes' => 99,
        ]);
        DB::table('charger_work_queue')->truncate();
        $this->resetGateway();

        // Cold-start: re-enqueue every charger.
        Artisan::call('boot:converge');

        $this->assertSame(1, DB::table('charger_work_queue')
            ->where('charger_id', $zId)->count(),
            'boot:converge must enqueue every charger');

        // Pump the reconciler — it should observe drift (applied=99, desired=11) and dispatch.
        $this->pumpAllDaemons();

        // Exactly one gateway call to charger Z, at the desired value (11).
        $callsToZ = $this->gatewayCalls($zExt);
        $this->assertCount(1, $callsToZ,
            "expected exactly one gateway call after boot:converge; got: " . json_encode($callsToZ));
        $this->assertSame(11, $callsToZ[0]['amperes']);

        $applied = DB::table('applied_states')->where('charger_id', $zId)->first();
        $this->assertSame(11, (int) $applied->amperes);
    }
}
