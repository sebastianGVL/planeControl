<?php

namespace App\Domain\Ocpp;

/**
 * Raised by `OcppGatewayClient::setLimit` on any non-success outcome (timeout, 5xx,
 * connection refused, etc.). The reconciler catches this and triggers backoff + requeue
 * (§9.1).
 *
 * The HTTP-level status code (if any) is preserved as the exception code so retry policies
 * can distinguish 4xx (client error — don't retry) from 5xx/timeout (do retry).
 */
final class GatewayException extends \RuntimeException {}
