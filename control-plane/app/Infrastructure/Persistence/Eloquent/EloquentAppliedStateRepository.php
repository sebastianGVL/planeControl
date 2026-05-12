<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\ChargerId;
use App\Domain\State\AppliedStateRepository;
use App\Domain\State\AppliedStateRow;
use App\Infrastructure\Persistence\Eloquent\Models\AppliedStateModel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class EloquentAppliedStateRepository implements AppliedStateRepository
{
    public function forCharger(ChargerId $id): AppliedStateRow
    {
        $row = AppliedStateModel::query()->find($id->uuid);
        if ($row === null) {
            return new AppliedStateRow(
                chargerId: $id,
                amperes: null,
                appliedAt: null,
                retryCount: 0,
                lastError: null,
                dirty: false,
                nextAttemptAt: null,
            );
        }
        return $this->toDomain($row);
    }

    public function markApplied(ChargerId $id, int $amperes, CarbonImmutable $when): void
    {
        AppliedStateModel::query()->updateOrInsert(
            ['charger_id' => $id->uuid],
            [
                'amperes'         => $amperes,
                'applied_at'      => $when,
                'retry_count'     => 0,
                'last_error'      => null,
                'dirty'           => false,
                'next_attempt_at' => null,
            ],
        );
    }

    public function markFailed(ChargerId $id, string $error, CarbonImmutable $when): void
    {
        DB::statement(<<<SQL
            INSERT INTO applied_states (charger_id, retry_count, last_error, dirty)
            VALUES (?, 1, ?, true)
            ON CONFLICT (charger_id) DO UPDATE
              SET retry_count = applied_states.retry_count + 1,
                  last_error  = EXCLUDED.last_error,
                  dirty       = true
        SQL, [$id->uuid, $error]);
    }

    private function toDomain(AppliedStateModel $r): AppliedStateRow
    {
        return new AppliedStateRow(
            chargerId: new ChargerId($r->charger_id),
            amperes: $r->amperes !== null ? (int) $r->amperes : null,
            appliedAt: $r->applied_at ? CarbonImmutable::parse($r->applied_at) : null,
            retryCount: (int) $r->retry_count,
            lastError: $r->last_error,
            dirty: (bool) $r->dirty,
            nextAttemptAt: $r->next_attempt_at ? CarbonImmutable::parse($r->next_attempt_at) : null,
        );
    }
}
