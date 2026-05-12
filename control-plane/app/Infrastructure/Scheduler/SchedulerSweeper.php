<?php

namespace App\Infrastructure\Scheduler;

use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\GroupId;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

final class SchedulerSweeper
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ResolveGroupAction $resolve,
        private readonly LoggerInterface $log,
        private readonly int $batchSize = 100,
    ) {}

    public function tick(): int
    {
        $touched = $this->db->transaction(function () {
            $rows = $this->db->select(<<<SQL
                SELECT id, group_id
                FROM scheduled_reconciles
                WHERE fired_at IS NULL AND fire_at <= now()
                ORDER BY fire_at
                FOR UPDATE SKIP LOCKED
                LIMIT ?
            SQL, [$this->batchSize]);

            if (empty($rows)) return [];

            $ids = array_map(fn($r) => $r->id, $rows);
            $this->db->table('scheduled_reconciles')
                ->whereIn('id', $ids)
                ->update(['fired_at' => now()]);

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

        return count($touched);
    }
}
