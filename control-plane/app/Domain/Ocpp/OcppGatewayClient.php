<?php

namespace App\Domain\Ocpp;

interface OcppGatewayClient
{
    /**
     * Sends a set-limit command to the downstream OCPP gateway (§11.1).
     *
     * @throws GatewayException on any non-success outcome.
     */
    public function setLimit(SetLimitRequest $request): SetLimitResult;
}
