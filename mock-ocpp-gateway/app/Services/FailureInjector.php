<?php

namespace App\Services;

final class FailureInjector
{
    /** @var array<string, array{message: string, until: ?float}> */
    private array $injections = [];

    public function fail(string $externalId, string $message): void
    {
        $this->injections[$externalId] = ['message' => $message, 'until' => null];
    }

    public function failUntil(string $externalId, string $message, float $unixUntil): void
    {
        $this->injections[$externalId] = ['message' => $message, 'until' => $unixUntil];
    }

    public function takeIfFailing(string $externalId): ?string
    {
        if (!isset($this->injections[$externalId])) return null;
        $injection = $this->injections[$externalId];
        if ($injection['until'] === null) {
            unset($this->injections[$externalId]);
            return $injection['message'];
        }
        if (microtime(true) >= $injection['until']) {
            unset($this->injections[$externalId]);
            return null;
        }
        return $injection['message'];
    }

    public function clear(): void { $this->injections = []; }
}
