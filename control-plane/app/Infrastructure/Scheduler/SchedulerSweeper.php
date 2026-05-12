<?php

namespace App\Infrastructure\Scheduler;

use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\GroupId;
use App\Domain\Rule\RuleRepository;
use App\Domain\Sharding\ShardOwnership;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

final class SchedulerSweeper
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ResolveGroupAction $resolve,
        private readonly ShardOwnership $shards,
        private readonly LoggerInterface $log,
        private readonly RuleRepository $rules,
        private readonly int $batchSize = 100,
    ) {}

    public function tick(): int
    {
        $ownedGroupIds = $this->shards->ownedGroupIds();
        if (empty($ownedGroupIds)) return 0;

        $touched = $this->db->transaction(function () use ($ownedGroupIds) {
            $rows = $this->db->select(<<<SQL
                SELECT id, group_id
                FROM scheduled_reconciles
                WHERE fired_at IS NULL
                  AND fire_at <= now()
                  AND group_id = ANY(?::uuid[])
                ORDER BY fire_at
                FOR UPDATE SKIP LOCKED
                LIMIT ?
            SQL, ['{' . implode(',', $ownedGroupIds) . '}', $this->batchSize]);

            if (empty($rows)) return [];

            $ids = array_map(fn($r) => $r->id, $rows);
            $this->db->table('scheduled_reconciles')
                ->whereIn('id', $ids)
                ->update(['fired_at' => $this->db->raw('CURRENT_TIMESTAMP(3)')]);

            return $rows;
        });

        if (empty($touched)) return 0;

        $byGroup = [];
        foreach ($touched as $row) {
            $byGroup[$row->group_id] = true;
        }
        foreach (array_keys($byGroup) as $gid) {
            try {
                $this->resolve->execute(new GroupId($gid));
            } catch (\Throwable $e) {
                $this->log->error('scheduler_sweeper:resolve_failed', [
                    'group_id' => $gid,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        $this->rules->finalizeExpired(\Carbon\CarbonImmutable::now());

        return count($touched);
    }
}
