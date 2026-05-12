<?php

namespace App\Infrastructure\Reconciler;

use App\Application\Reconciler\ChargerTick;
use App\Domain\Common\ChargerId;
use App\Domain\Sharding\ShardOwnership;
use App\Infrastructure\Audit\BufferedAuditWriter;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

final class ReconcilerWorker
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ChargerTick $tick,
        private readonly ShardOwnership $shards,
        private readonly LoggerInterface $log,
        private readonly string $workerId,
        private readonly BufferedAuditWriter $audit,
        private readonly int $concurrency = 50,
    ) {}

    public function tick(): int
    {
        $ownedChargerIds = $this->shards->ownedChargerIds();
        if (empty($ownedChargerIds)) return 0;

        $claims = $this->db->transaction(function () use ($ownedChargerIds) {
            $rows = $this->db->select(<<<SQL
                SELECT charger_id
                FROM charger_work_queue
                WHERE claimed_at IS NULL
                  AND (next_attempt_at IS NULL OR next_attempt_at <= now())
                  AND charger_id = ANY(?::uuid[])
                ORDER BY enqueued_at
                FOR UPDATE SKIP LOCKED
                LIMIT ?
            SQL, ['{' . implode(',', $ownedChargerIds) . '}', $this->concurrency]);

            if (empty($rows)) return [];

            $ids = array_map(fn($r) => $r->charger_id, $rows);
            $this->db->table('charger_work_queue')
                ->whereIn('charger_id', $ids)
                ->update([
                    'claimed_at' => $this->db->raw('CURRENT_TIMESTAMP(3)'),
                    'claimed_by' => $this->workerId,
                ]);

            return $rows;
        });

        foreach ($claims as $claim) {
            try {
                $this->tick->execute(new ChargerId($claim->charger_id));
            } catch (\Throwable $e) {
                $this->log->error('reconciler:tick_crashed', [
                    'charger_id' => $claim->charger_id,
                    'error'      => $e->getMessage(),
                ]);
            } finally {
                $this->finalize($claim->charger_id);
            }
        }

        $this->audit->flush();

        return count($claims);
    }

    private function finalize(string $chargerId): void
    {
        $reEnqueued = $this->db->table('charger_work_queue')
            ->where('charger_id', $chargerId)
            ->where('claimed_by', $this->workerId)
            ->where('dirty', true)
            ->update([
                'claimed_at'  => null,
                'claimed_by'  => null,
                'dirty'       => false,
                'enqueued_at' => $this->db->raw('CURRENT_TIMESTAMP(3)'),
            ]);

        if ($reEnqueued === 0) {
            $this->db->table('charger_work_queue')
                ->where('charger_id', $chargerId)
                ->where('claimed_by', $this->workerId)
                ->where('dirty', false)
                ->delete();
        }
    }
}
