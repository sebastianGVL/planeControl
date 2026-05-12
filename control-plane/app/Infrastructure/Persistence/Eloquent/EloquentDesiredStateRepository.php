<?php

namespace App\Infrastructure\Persistence\Eloquent;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Resolver\DesiredStateMap;
use App\Domain\State\DesiredStateRepository;
use App\Domain\State\DesiredStateRow;
use App\Infrastructure\Persistence\Eloquent\Models\DesiredStateModel;
use Carbon\CarbonImmutable;

final class EloquentDesiredStateRepository implements DesiredStateRepository
{
    public function forCharger(ChargerId $id): ?DesiredStateRow
    {
        $row = DesiredStateModel::query()->find($id->uuid);
        return $row ? $this->toDomain($row) : null;
    }

    public function forGroup(GroupId $g): array
    {
        $rows = DesiredStateModel::query()
            ->whereIn('charger_id', function ($query) use ($g) {
                $query->select('id')->from('chargers')->where('group_id', $g->uuid);
            })
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[$r->charger_id] = $this->toDomain($r);
        }
        return $out;
    }

    public function writeAll(GroupId $g, DesiredStateMap $map): void
    {
        if (empty($map->all())) return;

        $now = CarbonImmutable::now();
        $rows = [];
        foreach ($map->all() as $chargerIdStr => $alloc) {
            $rows[] = [
                'charger_id'     => $chargerIdStr,
                'amperes'        => $alloc->amperes->value,
                'source_rule_id' => $alloc->sourceRuleId?->uuid,
                'updated_at'     => $now,
            ];
        }
        DesiredStateModel::query()->upsert(
            $rows,
            uniqueBy: ['charger_id'],
            update: ['amperes', 'source_rule_id', 'updated_at'],
        );
    }

    private function toDomain(DesiredStateModel $r): DesiredStateRow
    {
        return new DesiredStateRow(
            chargerId: new ChargerId($r->charger_id),
            amperes: new Amperes((int) $r->amperes),
            sourceRuleId: $r->source_rule_id ? new RuleId($r->source_rule_id) : null,
            updatedAt: CarbonImmutable::parse($r->updated_at),
        );
    }
}
