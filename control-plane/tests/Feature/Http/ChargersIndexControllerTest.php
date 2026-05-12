<?php

namespace Tests\Feature\Http;

use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\GroupId;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Infrastructure\Ocpp\InMemoryFakeOcppGatewayClient;
use App\Infrastructure\Reconciler\ReconcilerWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class ChargersIndexControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(OcppGatewayClient::class, new InMemoryFakeOcppGatewayClient());
    }

    public function test_index_returns_status_for_every_charger(): void
    {
        $gid = $this->postJson('/api/v1/groups', ['name' => 'g', 'max_amperes' => 200])->json('id');
        $aId = $this->postJson("/api/v1/groups/$gid/chargers", [
            'name' => 'a', 'external_id' => 'sn-a', 'hardware_max_amperes' => 32, 'confirmation_required' => false,
        ])->json('id');
        $bId = $this->postJson("/api/v1/groups/$gid/chargers", [
            'name' => 'b', 'external_id' => 'sn-b', 'hardware_max_amperes' => 24, 'confirmation_required' => false,
        ])->json('id');

        $this->postJson("/api/v1/groups/$gid/rules", [
            'source' => 's', 'type' => 'fixed_cap', 'priority' => 800,
            'params' => ['target_charger_id' => $aId, 'amperes' => 10],
        ]);
        $this->app->make(ResolveGroupAction::class)->execute(new GroupId($gid));
        $this->app->make(ReconcilerWorker::class)->tick();

        $resp = $this->getJson("/api/v1/groups/$gid/chargers");
        $resp->assertStatus(200);

        $body = $resp->json();
        $this->assertCount(2, $body);

        $byId = collect($body)->keyBy('id');
        $a = $byId[$aId];
        $b = $byId[$bId];

        $this->assertSame(10, $a['desired_amperes']);
        $this->assertSame(10, $a['applied_amperes']);
        $this->assertFalse($a['drift']);
        $this->assertNotNull($a['source_rule_id']);

        $this->assertSame(24, $b['desired_amperes']);
        $this->assertSame(24, $b['applied_amperes']);
        $this->assertFalse($b['drift']);
        $this->assertNull($b['source_rule_id']);
    }

    public function test_index_404_when_group_not_found(): void
    {
        $this->getJson('/api/v1/groups/11111111-1111-4111-8111-111111111111/chargers')
            ->assertStatus(404);
    }
}
