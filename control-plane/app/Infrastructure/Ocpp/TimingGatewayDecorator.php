<?php

namespace App\Infrastructure\Ocpp;

use App\Domain\Ocpp\OcppGatewayClient;
use App\Domain\Ocpp\SetLimitRequest;
use App\Domain\Ocpp\SetLimitResult;

final class TimingGatewayDecorator implements OcppGatewayClient
{
    /** @var float[] millisecond durations */
    private array $durations = [];

    public function __construct(private readonly OcppGatewayClient $inner) {}

    public function setLimit(SetLimitRequest $request): SetLimitResult
    {
        $started = microtime(true);
        try {
            return $this->inner->setLimit($request);
        } finally {
            $this->durations[] = (microtime(true) - $started) * 1000;
        }
    }

    /** @return float[] */
    public function durations(): array
    {
        return $this->durations;
    }
}
