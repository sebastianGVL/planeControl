<?php

namespace App\Infrastructure\Ocpp;

use App\Domain\Ocpp\GatewayException;
use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Ocpp\SetLimitRequest;
use App\Domain\Ocpp\SetLimitResult;
use Illuminate\Support\Facades\Log;

final class LoggingGatewayDecorator implements OcppGatewayClient
{
    public function __construct(private readonly OcppGatewayClient $inner) {}

    public function setLimit(SetLimitRequest $request): SetLimitResult
    {
        Log::info('gateway:set_limit:request', [
            'charger_external_id' => $request->chargerExternalId,
            'amperes'             => $request->amperes,
            'await_ack'           => $request->awaitAck,
        ]);

        try {
            $result = $this->inner->setLimit($request);
            Log::info('gateway:set_limit:ok', [
                'charger_external_id' => $request->chargerExternalId,
                'amperes'             => $request->amperes,
                'confirmed_amperes'   => $result->confirmedAmperes,
            ]);
            return $result;
        } catch (GatewayException $e) {
            Log::warning('gateway:set_limit:fail', [
                'charger_external_id' => $request->chargerExternalId,
                'error'               => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}
