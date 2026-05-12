<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Rule\ConcurrentRuleWriteException;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleNotFoundException;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\SupersedeResult;
use App\Infrastructure\Persistence\Eloquent\Models\RuleModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;

final class EloquentRuleRepository implements RuleRepository
{
    public function __construct(private readonly ConnectionInterface $db) {}

    public function activeForGroup(GroupId $g): array
    {
        // §5.3 step 2 ordering: DESC priority, DESC created_at.
        // Paused rules ARE included; EligibilityFilter strips them.
        $rows = RuleModel::query()
            ->where('group_id', $g->uuid)
            ->whereNull('superseded_at')
            ->orderByDesc('priority')
            ->orderByDesc('created_at')
            ->get();

        return $rows->map(fn(RuleModel $r) => $this->toDomain($r))->all();
    }

    public function byId(RuleId $id): Rule
    {
        $row = RuleModel::query()->find($id->uuid);
        if ($row === null) {
            throw new RuleNotFoundException("Rule not found: {$id->uuid}");
        }
        return $this->toDomain($row);
    }

    public function supersedeAndInsert(Rule $new): SupersedeResult
    {
        try {
            return $this->db->transaction(function () use ($new) {
                $supersededCount = RuleModel::query()
                    ->where('group_id', $new->groupId->uuid)
                    ->where('source', $new->source)
                    ->whereNull('superseded_at')
                    ->lockForUpdate()
                    ->update(['superseded_at' => $new->createdAt, 'supersede_reason' => 'replaced']);

                RuleModel::query()->insert($this->toRow($new));

                return new SupersedeResult(supersededCount: $supersededCount);
            });
        } catch (QueryException $e) {
            if ($this->isUniqueViolation($e)) {
                throw new ConcurrentRuleWriteException($new->source, $new->groupId, previous: $e);
            }
            throw $e;
        }
    }

    public function markPreviousObsolete(Rule $newRule): int
    {
        if ($newRule->type === \App\Domain\Rule\RuleType::ScheduledCap) {
            return 0;
        }

        $newTarget = $newRule->params['target_charger_id'] ?? null;

        return \Illuminate\Support\Facades\DB::update(<<<SQL
            UPDATE rules
            SET effective_until = LEAST(COALESCE(effective_until, ?), ?),
                updated_at = ?
            WHERE superseded_at IS NULL
              AND id != ?
              AND group_id = ?
              AND type = ?
              AND (params ->> 'target_charger_id') IS NOT DISTINCT FROM ?
        SQL, [
            $newRule->createdAt,
            $newRule->createdAt,
            $newRule->createdAt,
            $newRule->id->uuid,
            $newRule->groupId->uuid,
            $newRule->type->value,
            $newTarget,
        ]);
    }

    public function update(Rule $rule): void
    {
        RuleModel::query()->whereKey($rule->id->uuid)->update($this->toRow($rule));
    }

    public function setStatus(
        RuleId $id,
        RuleStatus $status,
        ?string $by,
        ?string $reason,
        ?CarbonImmutable $until,
        CarbonImmutable $now,
    ): void {
        RuleModel::query()->whereKey($id->uuid)->update([
            'status'       => $status->value,
            'paused_by'    => $status === RuleStatus::Paused ? $by : null,
            'pause_reason' => $status === RuleStatus::Paused ? $reason : null,
            'paused_until' => $status === RuleStatus::Paused ? $until : null,
            'updated_at'   => $now,
        ]);
    }

    public function softDelete(RuleId $id, CarbonImmutable $now, string $reason = 'deleted'): void
    {
        RuleModel::query()->whereKey($id->uuid)->update([
            'superseded_at'    => $now,
            'supersede_reason' => $reason,
            'updated_at'       => $now,
        ]);
    }

    public function finalizeExpired(CarbonImmutable $now): array
    {
        // One SQL statement: mark all rules whose effective_until passed OR
        // whose scheduled_cap last period ended. RETURNING gives us the affected
        // group_ids so the caller can re-resolve.
        $rows = \Illuminate\Support\Facades\DB::select(<<<SQL
            UPDATE rules
            SET superseded_at = ?,
                supersede_reason = 'expired',
                updated_at = ?
            WHERE superseded_at IS NULL
              AND (
                  (effective_until IS NOT NULL AND effective_until <= ?)
                  OR (
                      type = 'scheduled_cap'
                      AND COALESCE(
                          (SELECT MAX((p ->> 'to')::timestamptz)
                           FROM jsonb_array_elements(params -> 'periods') AS p),
                          '9999-12-31'::timestamptz
                      ) <= ?
                  )
              )
            RETURNING group_id
        SQL, [$now, $now, $now, $now]);

        return array_values(array_unique(array_map(fn($r) => $r->group_id, $rows)));
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        // Postgres SQLSTATE 23505 = unique_violation
        return $e->getCode() === '23505'
            || (isset($e->errorInfo[0]) && $e->errorInfo[0] === '23505');
    }

    private function toRow(Rule $r): array
    {
        return [
            'id'              => $r->id->uuid,
            'group_id'        => $r->groupId->uuid,
            'source'          => $r->source,
            'type'            => $r->type->value,
            'priority'        => $r->priority,
            'status'          => $r->status->value,
            'params'          => json_encode($r->params, JSON_THROW_ON_ERROR),
            'effective_from'  => $r->effectiveFrom,
            'effective_until' => $r->effectiveUntil,
            'superseded_at'   => $r->supersededAt,
            'supersede_reason' => $r->supersedeReason,
            'paused_by'       => $r->pausedBy,
            'pause_reason'    => $r->pauseReason,
            'paused_until'    => $r->pausedUntil,
            'created_at'      => $r->createdAt,
            'updated_at'      => $r->updatedAt,
        ];
    }

    private function toDomain(RuleModel $r): Rule
    {
        $params = is_array($r->params) ? $r->params : (json_decode($r->params, true) ?? []);

        return new Rule(
            id: new RuleId($r->id),
            groupId: new GroupId($r->group_id),
            source: $r->source,
            type: RuleType::from($r->type),
            priority: (int) $r->priority,
            status: RuleStatus::from($r->status),
            params: $params,
            effectiveFrom: $r->effective_from ? CarbonImmutable::parse($r->effective_from) : null,
            effectiveUntil: $r->effective_until ? CarbonImmutable::parse($r->effective_until) : null,
            supersededAt: $r->superseded_at ? CarbonImmutable::parse($r->superseded_at) : null,
            supersedeReason: $r->supersede_reason,
            pausedBy: $r->paused_by,
            pauseReason: $r->pause_reason,
            pausedUntil: $r->paused_until ? CarbonImmutable::parse($r->paused_until) : null,
            createdAt: CarbonImmutable::parse($r->created_at),
            updatedAt: CarbonImmutable::parse($r->updated_at),
        );
    }
}
