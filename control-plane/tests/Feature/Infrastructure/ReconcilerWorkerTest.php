<?php

namespace Tests\Feature\Infrastructure;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Rule\RuleType;
use App\Infrastructure\Ocpp\InMemoryFakeOcppGatewayClient;
use App\Infrastructure\Reconciler\ReconcilerWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ReconcilerWorkerTest extends TestCase
{
    use RefreshDatabase;

    private InMemoryFakeOcppGatewayClient $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new InMemoryFakeOcppGatewayClient();
        $this->app->instance(OcppGatewayClient::class, $this->gateway);
    }

    private function setupChargerWithRule(int $amperes): array
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, false,
        ));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c->id->uuid, 'amperes' => $amperes],
        ));
        $this->app->make(ResolveGroupAction::class)->execute($g->id);
        return [$g, $c];
    }

    public function test_tick_with_empty_queue_processes_zero(): void
    {
        $processed = $this->app->make(ReconcilerWorker::class)->tick();
        $this->assertSame(0, $processed);
    }

    public function test_tick_claims_queued_charger_and_calls_gateway(): void
    {
        [$g, $c] = $this->setupChargerWithRule(15);
        $this->assertSame(1, DB::table('charger_work_queue')->count());

        $processed = $this->app->make(ReconcilerWorker::class)->tick();

        $this->assertSame(1, $processed);
        $this->assertCount(1, $this->gateway->received);
        $this->assertSame(15, $this->gateway->received[0]->amperes);

        $this->assertSame(0, DB::table('charger_work_queue')->count(),
            'after successful tick, queue row should be deleted');
    }

    public function test_per_charger_failure_isolation(): void
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $cA = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'a', 'sn-fail', 32, false,
        ));
        $cB = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'b', 'sn-ok', 32, false,
        ));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'a-src', RuleType::FixedCap, 800,
            ['target_charger_id' => $cA->id->uuid, 'amperes' => 5],
        ));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'b-src', RuleType::FixedCap, 800,
            ['target_charger_id' => $cB->id->uuid, 'amperes' => 10],
        ));
        $this->app->make(ResolveGroupAction::class)->execute($g->id);

        $this->gateway->failNextCallTo('sn-fail');

        $this->app->make(ReconcilerWorker::class)->tick();

        $this->assertCount(2, $this->gateway->received);
        $aApplied = DB::table('applied_states')->where('charger_id', $cA->id->uuid)->first();
        $bApplied = DB::table('applied_states')->where('charger_id', $cB->id->uuid)->first();
        $this->assertNull($aApplied->amperes);
        $this->assertSame(10, (int) $bApplied->amperes);
    }
}
