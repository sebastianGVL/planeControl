<?php

namespace Tests\Feature;

use App\Services\CallLog;
use App\Services\FailureInjector;
use Tests\TestCase;

final class SetLimitControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(CallLog::class)->clear();
        $this->app->make(FailureInjector::class)->clear();
    }

    public function test_fire_and_forget_returns_immediately_with_requested_amperes(): void
    {
        $resp = $this->postJson('/api/v1/set-limit', [
            'charger_external_id' => 'OCPP-001',
            'amperes'             => 25,
            'await_ack'           => false,
        ]);
        $resp->assertStatus(200);
        $resp->assertJson(['confirmed_amperes' => 25]);
    }

    public function test_await_ack_returns_with_confirmed_amperes(): void
    {
        $resp = $this->postJson('/api/v1/set-limit', [
            'charger_external_id' => 'OCPP-001',
            'amperes'             => 32,
            'await_ack'           => true,
        ]);
        $resp->assertStatus(200);
        $resp->assertJson(['confirmed_amperes' => 32]);
        $this->assertGreaterThanOrEqual(0, $resp->json('duration_ms'));
    }

    public function test_call_is_logged(): void
    {
        $this->postJson('/api/v1/set-limit', [
            'charger_external_id' => 'OCPP-XYZ',
            'amperes'             => 7,
            'await_ack'           => false,
        ]);

        $log = $this->app->make(CallLog::class);
        $this->assertCount(1, $log->all());
        $this->assertSame('OCPP-XYZ', $log->all()[0]['charger_external_id']);
        $this->assertSame(7, $log->all()[0]['amperes']);
    }

    public function test_injected_failure_returns_500(): void
    {
        $this->app->make(FailureInjector::class)->fail('OCPP-001', 'simulated outage');

        $resp = $this->postJson('/api/v1/set-limit', [
            'charger_external_id' => 'OCPP-001',
            'amperes'             => 10,
            'await_ack'           => false,
        ]);
        $resp->assertStatus(500);
        $resp->assertJsonFragment(['error' => 'simulated outage']);
    }

    public function test_validates_required_fields(): void
    {
        $this->postJson('/api/v1/set-limit', [])->assertStatus(422);
    }
}
