<?php

namespace App\Services;

final class CallLog
{
    /** @var array<int, array{charger_external_id: string, amperes: int, await_ack: bool, at: float}> */
    private array $entries = [];

    public function record(string $externalId, int $amperes, bool $awaitAck): void
    {
        $this->entries[] = [
            'charger_external_id' => $externalId,
            'amperes'             => $amperes,
            'await_ack'           => $awaitAck,
            'at'                  => microtime(true),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function all(): array { return $this->entries; }

    public function clear(): void { $this->entries = []; }
}
