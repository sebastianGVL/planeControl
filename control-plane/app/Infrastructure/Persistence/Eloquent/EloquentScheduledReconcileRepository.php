<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\State\ScheduledReconcileRepository;
use App\Infrastructure\Persistence\Eloquent\Models\ScheduledReconcileModel;
use Carbon\CarbonImmutable;
use Ramsey\Uuid\Uuid;

final class EloquentScheduledReconcileRepository implements ScheduledReconcileRepository
{
    public function schedule(GroupId $g, CarbonImmutable $fireAt, string $reason, ?RuleId $sourceRuleId): void
    {
        ScheduledReconcileModel::query()->insert([
            'id'              => Uuid::uuid4()->toString(),
            'group_id'        => $g->uuid,
            'fire_at'         => $fireAt,
            'reason'          => $reason,
            'source_rule_id'  => $sourceRuleId?->uuid,
        ]);
    }

    public function cancelForRule(RuleId $id): void
    {
        // Only remove rows that haven't fired yet — preserve fired rows for audit.
        ScheduledReconcileModel::query()
            ->where('source_rule_id', $id->uuid)
            ->whereNull('fired_at')
            ->delete();
    }
}
