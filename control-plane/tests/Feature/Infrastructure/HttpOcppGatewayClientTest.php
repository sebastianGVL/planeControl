<?php

namespace Tests\Feature\Infrastructure;

use App\Domain\Ocpp\GatewayException;
use App\Domain\Ocpp\SetLimitRequest;
use App\Infrastructure\Ocpp\HttpOcppGatewayClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class HttpOcppGatewayClientTest extends TestCase
{
    public function test_success_returns_set_limit_result(): void
    {
        Http::fake([
            'http://gateway/api/v1/set-limit' => Http::response([
                'confirmed_amperes' => 20,
                'duration_ms'       => 142,
            ], 200),
        ]);

        $client = new HttpOcppGatewayClient(baseUrl: 'http://gateway', timeoutMs: 5_000);
        $result = $client->setLimit(new SetLimitRequest('OCPP-001', 20, awaitAck: true));

        $this->assertSame(20, $result->confirmedAmperes);
        $this->assertSame(142, $result->durationMs);

        Http::assertSent(function ($req) {
            return $req->url() === 'http://gateway/api/v1/set-limit'
                && $req->method() === 'POST'
                && $req['charger_external_id'] === 'OCPP-001'
                && $req['amperes'] === 20
                && $req['await_ack'] === true;
        });
    }

    public function test_4xx_response_throws_gateway_exception(): void
    {
        Http::fake([
            'http://gateway/api/v1/set-limit' => Http::response(['error' => 'bad request'], 400),
        ]);

        $this->expectException(GatewayException::class);
        (new HttpOcppGatewayClient('http://gateway', 5_000))
            ->setLimit(new SetLimitRequest('x', 1, false));
    }

    public function test_5xx_response_throws_gateway_exception(): void
    {
        Http::fake([
            'http://gateway/api/v1/set-limit' => Http::response('upstream down', 500),
        ]);

        $this->expectException(GatewayException::class);
        (new HttpOcppGatewayClient('http://gateway', 5_000))
            ->setLimit(new SetLimitRequest('x', 1, false));
    }

    public function test_connection_error_throws_gateway_exception(): void
    {
        $client = new HttpOcppGatewayClient('http://127.0.0.1:1', timeoutMs: 100);
        $this->expectException(GatewayException::class);
        $client->setLimit(new SetLimitRequest('x', 1, false));
    }
}
