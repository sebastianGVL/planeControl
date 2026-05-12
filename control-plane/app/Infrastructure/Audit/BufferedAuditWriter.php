<?php

namespace App\Infrastructure\Audit;

use App\Domain\State\AuditEvent;
use App\Domain\State\AuditWriter;
use App\Infrastructure\Persistence\Eloquent\Models\AuditEventModel;

/**
 * §10.2 non-blocking audit writer.
 *
 * `record()` appends to an in-process ring buffer — no I/O. `flush()` batch-inserts and
 * drains. Under sustained pressure, oldest entries drop (we never trade memory for audit
 * history per spec §10.2 "audit is observability, not the source of truth").
 */
final class BufferedAuditWriter implements AuditWriter
{
    /** @var AuditEvent[] */
    private array $buffer = [];
    private int $droppedCount = 0;

    public function __construct(private readonly int $maxBuffer = 10_000) {}

    public function record(AuditEvent $event): void
    {
        if (count($this->buffer) >= $this->maxBuffer) {
            array_shift($this->buffer);
            $this->droppedCount++;
        }
        $this->buffer[] = $event;
    }

    public function flush(): int
    {
        if (empty($this->buffer)) return 0;

        $batch = $this->buffer;
        $this->buffer = [];

        $rows = array_map(fn(AuditEvent $e) => [
            'type'        => $e->type,
            'charger_id'  => $e->chargerId?->uuid,
            'group_id'    => $e->groupId?->uuid,
            'rule_id'     => $e->ruleId?->uuid,
            'payload'     => json_encode($e->payload, JSON_THROW_ON_ERROR),
            'occurred_at' => $e->occurredAt,
        ], $batch);

        AuditEventModel::query()->insert($rows);
        return count($rows);
    }

    public function droppedCount(): int
    {
        return $this->droppedCount;
    }
}
