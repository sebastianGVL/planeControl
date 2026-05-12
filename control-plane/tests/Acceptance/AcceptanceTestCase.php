<?php

namespace Tests\Acceptance;

use App\Infrastructure\Audit\BufferedAuditWriter;
use App\Infrastructure\Outbox\OutboxPoller;
use App\Infrastructure\Reconciler\ReconcilerWorker;
use App\Infrastructure\Scheduler\SchedulerSweeper;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class AcceptanceTestCase extends TestCase
{
    use DatabaseMigrations;

    protected string $gatewayBase = 'http://localhost:8081';

    protected function setUp(): void
    {
        parent::setUp();
        $this->resetGateway();
    }

    protected function pumpDaemons(int $cycles = 1): void
    {
        for ($i = 0; $i < $cycles; $i++) {
            $this->app->make(OutboxPoller::class)->tick();
            $this->app->make(ReconcilerWorker::class)->tick();
            $this->app->make(BufferedAuditWriter::class)->flush();
        }
    }

    protected function pumpScheduler(int $cycles = 1): void
    {
        for ($i = 0; $i < $cycles; $i++) {
            $this->app->make(SchedulerSweeper::class)->tick();
        }
    }

    protected function pumpAllDaemons(int $cycles = 1): void
    {
        for ($i = 0; $i < $cycles; $i++) {
            $this->app->make(SchedulerSweeper::class)->tick();
            $this->app->make(\App\Infrastructure\Outbox\OutboxPoller::class)->tick();
            $this->app->make(\App\Infrastructure\Reconciler\ReconcilerWorker::class)->tick();
            $this->app->make(\App\Infrastructure\Audit\BufferedAuditWriter::class)->flush();
        }
    }

    /** @return array<int, array<string, mixed>> */
    protected function gatewayCalls(?string $externalId = null): array
    {
        $resp = Http::get($this->gatewayBase . '/api/test/calls');
        $resp->throw();
        $all = $resp->json();
        if ($externalId === null) return $all;
        return array_values(array_filter($all, fn($c) => $c['charger_external_id'] === $externalId));
    }

    protected function injectGatewayFailure(string $externalId, string $message, ?int $durationMs = null): void
    {
        $payload = ['charger_external_id' => $externalId, 'message' => $message];
        if ($durationMs !== null) $payload['duration_ms'] = $durationMs;
        Http::post($this->gatewayBase . '/api/test/inject-failure', $payload)->throw();
    }

    protected function resetGateway(): void
    {
        Http::post($this->gatewayBase . '/api/test/reset')->throw();
    }

    protected function assertGatewayReceived(string $externalId, int $amperes): void
    {
        $calls = $this->gatewayCalls($externalId);
        $matching = array_filter($calls, fn($c) => $c['amperes'] === $amperes);
        $this->assertNotEmpty(
            $matching,
            "expected mock gateway to receive set-limit for $externalId at $amperes A; got: " . json_encode($calls),
        );
    }

    protected function assertGatewayReceivedNoCalls(string $externalId): void
    {
        $calls = $this->gatewayCalls($externalId);
        $this->assertEmpty(
            $calls,
            "expected no gateway calls for $externalId; got: " . json_encode($calls),
        );
    }

    /**
     * @param array<string, array{external_id: string, hardware_max: int, confirmation_required?: bool}> $chargers
     * @return array{groupId: string, chargers: array<string, array{id: string, external_id: string}>}
     */
    protected function bootstrapGroup(int $maxAmperes, array $chargers): array
    {
        $gid = $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => $maxAmperes])->json('id');
        $result = ['groupId' => $gid, 'chargers' => []];
        foreach ($chargers as $name => $cfg) {
            $resp = $this->postJson("/api/v1/groups/$gid/chargers", [
                'name'                   => $name,
                'external_id'            => $cfg['external_id'],
                'hardware_max_amperes'   => $cfg['hardware_max'],
                'confirmation_required'  => $cfg['confirmation_required'] ?? false,
            ]);
            $resp->assertStatus(201);
            $result['chargers'][$name] = [
                'id'          => $resp->json('id'),
                'external_id' => $cfg['external_id'],
            ];
        }
        return $result;
    }
}
