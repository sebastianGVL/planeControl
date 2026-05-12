<?php

namespace App\Infrastructure\Ocpp;

use App\Domain\Ocpp\GatewayException;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Ocpp\SetLimitRequest;
use App\Domain\Ocpp\SetLimitResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

final class HttpOcppGatewayClient implements OcppGatewayClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeoutMs,
    ) {}

    public function setLimit(SetLimitRequest $request): SetLimitResult
    {
        try {
            $response = Http::timeout($this->timeoutMs / 1000)
                ->acceptJson()
                ->asJson()
                ->post($this->baseUrl . '/api/v1/set-limit', [
                    'charger_external_id' => $request->chargerExternalId,
                    'amperes'             => $request->amperes,
                    'await_ack'           => $request->awaitAck,
                ]);

            if (!$response->successful()) {
                throw new GatewayException(
                    "Gateway returned HTTP {$response->status()}: " . $response->body(),
                    code: $response->status(),
                );
            }

            $body = $response->json();
            return new SetLimitResult(
                confirmedAmperes: (int) ($body['confirmed_amperes'] ?? $request->amperes),
                durationMs: (int) ($body['duration_ms'] ?? 0),
            );

        } catch (ConnectionException $e) {
            throw new GatewayException("Connection error: " . $e->getMessage(), previous: $e);
        } catch (RequestException $e) {
            throw new GatewayException("Request error: " . $e->getMessage(), previous: $e);
        }
    }
}
