<?php

namespace App\Infrastructure\Ocpp;

use App\Domain\Ocpp\GatewayException;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Ocpp\SetLimitRequest;
use App\Domain\Ocpp\SetLimitResult;

final class InMemoryFakeOcppGatewayClient implements OcppGatewayClient
{
    /** @var SetLimitRequest[] */
    public array $received = [];

    /** @var array<string, \Throwable> */
    private array $failures = [];

    /** @var array<string, int> */
    private array $confirmedOverrides = [];

    public function setLimit(SetLimitRequest $request): SetLimitResult
    {
        $this->received[] = $request;

        if (isset($this->failures[$request->chargerExternalId])) {
            $err = $this->failures[$request->chargerExternalId];
            unset($this->failures[$request->chargerExternalId]);
            throw $err;
        }

        $confirmed = $this->confirmedOverrides[$request->chargerExternalId]
            ?? $request->amperes;

        return new SetLimitResult(confirmedAmperes: $confirmed, durationMs: 0);
    }

    public function failNextCallTo(string $externalId, string $message = 'simulated failure'): void
    {
        $this->failures[$externalId] = new GatewayException($message);
    }

    public function confirmAs(string $externalId, int $amperes): void
    {
        $this->confirmedOverrides[$externalId] = $amperes;
    }
}
