<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class CallLog
{
    public function record(string $externalId, int $amperes, bool $awaitAck): void
    {
        DB::table('gateway_calls')->insert([
            'charger_external_id' => $externalId,
            'amperes'             => $amperes,
            'await_ack'           => $awaitAck ? 1 : 0,
            'at'                  => microtime(true),
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    public function all(): array
    {
        return DB::table('gateway_calls')
            ->orderBy('id')
            ->get()
            ->map(fn($row) => [
                'charger_external_id' => $row->charger_external_id,
                'amperes'             => (int) $row->amperes,
                'await_ack'           => (bool) $row->await_ack,
                'at'                  => (float) $row->at,
            ])
            ->all();
    }

    public function clear(): void
    {
        DB::table('gateway_calls')->truncate();
    }
}
