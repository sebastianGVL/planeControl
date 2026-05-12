<?php

namespace App\Infrastructure\Outbox;

use App\Application\Resolver\ResolveGroupAction;
use App\Domain\Common\GroupId;
use App\Domain\Sharding\ShardOwnership;
use App\Infrastructure\Audit\BufferedAuditWriter;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

final class OutboxPoller
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ResolveGroupAction $resolve,
        private readonly ShardOwnership $shards,
        private readonly LoggerInterface $log,
        private readonly BufferedAuditWriter $audit,
        private readonly int $batchSize = 100,
    ) {}

    public function tick(): int
    {
        $ownedGroupIds = $this->shards->ownedGroupIds();
        if (empty($ownedGroupIds)) return 0;

        $touched = $this->db->transaction(function () use ($ownedGroupIds) {
            $rows = $this->db->select(<<<SQL
                SELECT id, group_id
                FROM outbox_events
                WHERE processed_at IS NULL
                  AND group_id = ANY(?::uuid[])
                ORDER BY id
                FOR UPDATE SKIP LOCKED
                LIMIT ?
            SQL, ['{' . implode(',', $ownedGroupIds) . '}', $this->batchSize]);

            if (empty($rows)) return [];

            $ids = array_map(fn($r) => $r->id, $rows);
            $this->db->table('outbox_events')
                ->whereIn('id', $ids)
                ->update(['processed_at' => $this->db->raw('CURRENT_TIMESTAMP(3)')]);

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
                $this->log->error('outbox_poller:resolve_failed', [
                    'group_id' => $gid,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        $this->audit->flush();

        return count($touched);
    }
}
