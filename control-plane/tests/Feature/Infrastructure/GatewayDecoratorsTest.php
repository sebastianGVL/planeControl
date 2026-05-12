<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Ocpp\GatewayException;
use App\Domain\Ocpp\SetLimitRequest;
use App\Infrastructure\Ocpp\InMemoryFakeOcppGatewayClient;
use App\Infrastructure\Ocpp\LoggingGatewayDecorator;
use App\Infrastructure\Ocpp\TimingGatewayDecorator;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

final class GatewayDecoratorsTest extends TestCase
{
    public function test_timing_decorator_passes_through_successful_call(): void
    {
        $inner = new InMemoryFakeOcppGatewayClient();
        $decorator = new TimingGatewayDecorator($inner);

        $result = $decorator->setLimit(new SetLimitRequest('x', 10, false));

        $this->assertSame(10, $result->confirmedAmperes);
        $this->assertCount(1, $inner->received);
    }

    public function test_timing_decorator_records_duration_on_success(): void
    {
        $inner = new InMemoryFakeOcppGatewayClient();
        $decorator = new TimingGatewayDecorator($inner);

        $decorator->setLimit(new SetLimitRequest('x', 10, false));

        $this->assertCount(1, $decorator->durations());
        $this->assertGreaterThanOrEqual(0, $decorator->durations()[0]);
    }

    public function test_timing_decorator_records_duration_on_failure(): void
    {
        $inner = new InMemoryFakeOcppGatewayClient();
        $inner->failNextCallTo('x', 'boom');
        $decorator = new TimingGatewayDecorator($inner);

        try {
            $decorator->setLimit(new SetLimitRequest('x', 10, false));
            $this->fail('expected GatewayException');
        } catch (GatewayException) { /* expected */ }

        $this->assertCount(1, $decorator->durations(),
            'timing must be recorded even on failure');
    }

    public function test_logging_decorator_logs_outgoing_requests(): void
    {
        Log::spy();
        $inner = new InMemoryFakeOcppGatewayClient();
        $decorator = new LoggingGatewayDecorator($inner);

        $decorator->setLimit(new SetLimitRequest('x', 10, false));

        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context) {
            return str_contains($message, 'gateway:set_limit')
                && $context['charger_external_id'] === 'x'
                && $context['amperes'] === 10;
        });
    }

    public function test_decorators_stack(): void
    {
        $base = new InMemoryFakeOcppGatewayClient();
        $timing = new TimingGatewayDecorator($base);
        $logging = new LoggingGatewayDecorator($timing);

        $logging->setLimit(new SetLimitRequest('x', 10, false));

        $this->assertCount(1, $base->received);
        $this->assertCount(1, $timing->durations());
    }
}
