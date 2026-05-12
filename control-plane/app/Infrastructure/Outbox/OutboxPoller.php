<?php

namespace App\Infrastructure\Outbox;

use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\GroupId;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

final class OutboxPoller
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ResolveGroupAction $resolve,
        private readonly LoggerInterface $log,
        private readonly int $batchSize = 100,
    ) {}

    public function tick(): int
    {
        $touchedGroups = $this->db->transaction(function () {
            $rows = $this->db->select(<<<SQL
                SELECT id, group_id
                FROM outbox_events
                WHERE processed_at IS NULL
                ORDER BY id
                FOR UPDATE SKIP LOCKED
                LIMIT ?
            SQL, [$this->batchSize]);

            if (empty($rows)) return [];

            $ids = array_map(fn($r) => $r->id, $rows);
            $this->db->table('outbox_events')
                ->whereIn('id', $ids)
                ->update(['processed_at' => now()]);

            return $rows;
        });

        if (empty($touchedGroups)) return 0;

        $byGroup = [];
        foreach ($touchedGroups as $row) {
            $byGroup[$row->group_id] = true;
        }
        foreach (array_keys($byGroup) as $gid) {
            try {
                $this->resolve->execute(new GroupId($gid));
            } catch (\Throwable $e) {
                $this->log->error('outbox_poller:resolve_failed', [
                    'group_id' => $gid,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        return count($touchedGroups);
    }
}
