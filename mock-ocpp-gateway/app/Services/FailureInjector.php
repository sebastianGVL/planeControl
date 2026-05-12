<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class FailureInjector
{
    public function fail(string $externalId, string $message): void
    {
        DB::table('gateway_failures')->upsert(
            [
                'charger_external_id' => $externalId,
                'message'             => $message,
                'until'               => null,
                'created_at'          => now(),
                'updated_at'          => now(),
            ],
            ['charger_external_id'],
            ['message', 'until', 'updated_at'],
        );
    }

    public function failUntil(string $externalId, string $message, float $unixUntil): void
    {
        DB::table('gateway_failures')->upsert(
            [
                'charger_external_id' => $externalId,
                'message'             => $message,
                'until'               => $unixUntil,
                'created_at'          => now(),
                'updated_at'          => now(),
            ],
            ['charger_external_id'],
            ['message', 'until', 'updated_at'],
        );
    }

    public function takeIfFailing(string $externalId): ?string
    {
        $row = DB::table('gateway_failures')
            ->where('charger_external_id', $externalId)
            ->first();

        if ($row === null) return null;

        if ($row->until === null) {
            DB::table('gateway_failures')->where('charger_external_id', $externalId)->delete();
            return $row->message;
        }

        if (microtime(true) >= (float) $row->until) {
            DB::table('gateway_failures')->where('charger_external_id', $externalId)->delete();
            return null;
        }

        return $row->message;
    }

    public function clear(): void
    {
        DB::table('gateway_failures')->truncate();
    }
}
