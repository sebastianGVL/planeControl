<?php

namespace Tests\Feature\Application;

use App\Application\Actions\CreateChargerAction;
use App\Application\Actions\CreateGroupAction;
use App\Application\Actions\CreateRuleAction;
use App\Application\Actions\Inputs\CreateChargerInput;
use App\Application\Actions\Inputs\CreateGroupInput;
use App\Application\Actions\Inputs\CreateRuleInput;
use App\Application\Reconciler\ChargerTick;
use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Reconciler\TickOutcome;
use App\Domain\Rule\RuleType;
use App\Domain\State\AppliedStateRepository;
use App\Infrastructure\Ocpp\InMemoryFakeOcppGatewayClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ChargerTickTest extends TestCase
{
    use RefreshDatabase;

    private InMemoryFakeOcppGatewayClient $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new InMemoryFakeOcppGatewayClient();
        $this->app->instance(OcppGatewayClient::class, $this->gateway);
    }

    private function bootstrapWithRule(int $amperes, bool $confirmationRequired = false): array
    {
        $g = $this->app->make(CreateGroupAction::class)->execute(new CreateGroupInput('g', 200));
        $c = $this->app->make(CreateChargerAction::class)->execute(new CreateChargerInput(
            $g->id->uuid, 'c', 'sn-'.bin2hex(random_bytes(3)), 32, $confirmationRequired,
        ));
        $this->app->make(CreateRuleAction::class)->execute(new CreateRuleInput(
            $g->id->uuid, 'src', RuleType::FixedCap, 800,
            ['target_charger_id' => $c->id->uuid, 'amperes' => $amperes],
        ));
        $this->app->make(ResolveGroupAction::class)->execute($g->id);
        return [$g, $c];
    }

    public function test_noop_when_desired_equals_applied(): void
    {
        [$g, $c] = $this->bootstrapWithRule(10);
        DB::table('applied_states')->insert([
            'charger_id'  => $c->id->uuid,
            'amperes'     => 10,
            'applied_at'  => now(),
            'retry_count' => 0,
            'dirty'       => false,
        ]);

        $outcome = $this->app->make(ChargerTick::class)->execute($c->id);

        $this->assertSame(TickOutcome::NoOp, $outcome);
        $this->assertCount(0, $this->gateway->received, 'no gateway call when no drift');
    }

    public function test_applies_via_fire_and_forget_when_confirmation_not_required(): void
    {
        [$g, $c] = $this->bootstrapWithRule(15, confirmationRequired: false);

        $outcome = $this->app->make(ChargerTick::class)->execute($c->id);

        $this->assertSame(TickOutcome::Applied, $outcome);
        $this->assertCount(1, $this->gateway->received);
        $this->assertSame($c->externalId, $this->gateway->received[0]->chargerExternalId);
        $this->assertSame(15, $this->gateway->received[0]->amperes);
        $this->assertFalse($this->gateway->received[0]->awaitAck);

        $applied = $this->app->make(AppliedStateRepository::class)->forCharger($c->id);
        $this->assertSame(15, $applied->amperes);
    }

    public function test_applies_with_awaitAck_when_confirmation_required(): void
    {
        [$g, $c] = $this->bootstrapWithRule(20, confirmationRequired: true);
        $this->gateway->confirmAs($c->externalId, 18);

        $outcome = $this->app->make(ChargerTick::class)->execute($c->id);

        $this->assertSame(TickOutcome::Applied, $outcome);
        $this->assertTrue($this->gateway->received[0]->awaitAck);

        $applied = $this->app->make(AppliedStateRepository::class)->forCharger($c->id);
        $this->assertSame(18, $applied->amperes);
    }

    public function test_failure_path_marks_failed_and_requeues_with_backoff(): void
    {
        [$g, $c] = $this->bootstrapWithRule(10);
        $this->gateway->failNextCallTo($c->externalId, 'connection refused');

        $outcome = $this->app->make(ChargerTick::class)->execute($c->id);

        $this->assertSame(TickOutcome::Failed, $outcome);

        $applied = $this->app->make(AppliedStateRepository::class)->forCharger($c->id);
        $this->assertNull($applied->amperes, 'applied_state.amperes stays null on failure');
        $this->assertSame(1, $applied->retryCount);
        $this->assertSame('connection refused', $applied->lastError);
        $this->assertTrue($applied->dirty);

        $wq = DB::table('charger_work_queue')->where('charger_id', $c->id->uuid)->first();
        $this->assertNotNull($wq->next_attempt_at);
    }

    public function test_emits_apply_attempted_audit_event_on_success(): void
    {
        [$g, $c] = $this->bootstrapWithRule(10);

        $this->app->make(ChargerTick::class)->execute($c->id);
        $this->app->make(\App\Infrastructure\Audit\BufferedAuditWriter::class)->flush();

        $row = DB::table('audit_events')
            ->where('charger_id', $c->id->uuid)
            ->where('type', 'apply_attempted')
            ->first();
        $this->assertNotNull($row);
        $this->assertSame('apply_attempted', $row->type);
        $payload = json_decode($row->payload, true);
        $this->assertTrue($payload['ok']);
        $this->assertSame(10, $payload['applied']);
    }

    public function test_emits_apply_attempted_audit_event_on_failure(): void
    {
        [$g, $c] = $this->bootstrapWithRule(10);
        $this->gateway->failNextCallTo($c->externalId, 'timeout');

        $this->app->make(ChargerTick::class)->execute($c->id);
        $this->app->make(\App\Infrastructure\Audit\BufferedAuditWriter::class)->flush();

        $row = DB::table('audit_events')
            ->where('charger_id', $c->id->uuid)
            ->where('type', 'apply_attempted')
            ->first();
        $this->assertNotNull($row);
        $payload = json_decode($row->payload, true);
        $this->assertFalse($payload['ok']);
        $this->assertSame('timeout', $payload['error']);
    }
}
