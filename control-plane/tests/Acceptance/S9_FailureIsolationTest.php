<?php

namespace Tests\Acceptance;

use App\Domain\Reconciler\BackoffPolicy;
use App\Domain\Reconciler\ExponentialBackoffPolicy;

final class S9_FailureIsolationTest extends AcceptanceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(
            BackoffPolicy::class,
            new ExponentialBackoffPolicy(startMs: 10, capMs: 100),
        );
    }

    public function test_failure_of_one_charger_does_not_block_others(): void
    {
        $bootstrap = $this->bootstrapGroup(200, [
            'X' => ['external_id' => 'OCPP-S9-X', 'hardware_max' => 32],
            'Y' => ['external_id' => 'OCPP-S9-Y', 'hardware_max' => 32],
        ]);
        $gid = $bootstrap['groupId'];
        $xId = $bootstrap['chargers']['X']['id'];
        $yId = $bootstrap['chargers']['Y']['id'];

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'sx', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $xId, 'amperes' => 5],
        ]);
        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 'sy', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $yId, 'amperes' => 7],
        ]);

        $this->injectGatewayFailure('OCPP-S9-X', 'simulated outage', durationMs: 200);

        $this->pumpDaemons();

        $this->assertGatewayReceived('OCPP-S9-Y', 7);

        $xApplied = $this->getJson("/api/v1/groups/$gid/chargers")->json();
        $xRow = collect($xApplied)->firstWhere('id', $xId);
        $this->assertNull($xRow['applied_amperes'], 'X failed → applied is null');
        $this->assertGreaterThanOrEqual(1, $xRow['retry_count']);

        usleep(250_000);
        $this->pumpDaemons(cycles: 3);

        $this->assertGatewayReceived('OCPP-S9-X', 5);
        $xApplied = $this->getJson("/api/v1/groups/$gid/chargers")->json();
        $xRow = collect($xApplied)->firstWhere('id', $xId);
        $this->assertSame(5, $xRow['applied_amperes']);
    }
}
