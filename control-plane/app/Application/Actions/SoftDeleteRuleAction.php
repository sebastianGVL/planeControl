<?php

namespace App\Application\Actions;

use App\Domain\Common\Clock;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleRepository;
use App\Domain\State\AuditEvent;
use App\Domain\State\AuditWriter;
use App\Domain\State\OutboxRepository;
use App\Domain\State\ScheduledReconcileRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class SoftDeleteRuleAction
{
    public function __construct(
        private ConnectionInterface $db,
        private RuleRepository $rules,
        private ScheduledReconcileRepository $scheduler,
        private OutboxRepository $outbox,
        private Clock $clock,
        private AuditWriter $audit,
    ) {}

    public function execute(RuleId $id): Rule
    {
        $existing = $this->rules->byId($id);

        if ($existing->supersededAt !== null) {
            return $existing;       // already deleted — idempotent
        }

        $deleted = $this->db->transaction(function () use ($existing) {
            $now = $this->clock->now();
            $this->rules->softDelete($existing->id, $now, 'deleted');
            $this->scheduler->cancelForRule($existing->id);
            $this->outbox->publish('rule_changed', $existing->groupId, [
                'rule_id' => $existing->id->uuid,
                'change'  => 'soft_deleted',
            ]);
            return $this->rules->byId($existing->id);
        });

        $this->audit->record(new AuditEvent(
            type: 'rule_deleted',
            chargerId: null,
            groupId: $deleted->groupId,
            ruleId: $deleted->id,
            payload: ['reason' => 'deleted'],
            occurredAt: $this->clock->now(),
        ));

        return $deleted;
    }
}
