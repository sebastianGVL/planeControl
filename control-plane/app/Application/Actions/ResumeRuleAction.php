<?php

namespace App\Application\Actions;

use App\Domain\Common\Clock;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStatus;
use App\Domain\State\AuditEvent;
use App\Domain\State\AuditWriter;
use App\Domain\State\OutboxRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class ResumeRuleAction
{
    public function __construct(
        private ConnectionInterface $db,
        private RuleRepository $rules,
        private OutboxRepository $outbox,
        private Clock $clock,
        private AuditWriter $audit,
    ) {}

    public function execute(RuleId $id): Rule
    {
        $existing = $this->rules->byId($id);

        if ($existing->status === RuleStatus::Active) {
            return $existing;
        }

        $resumed = $this->db->transaction(function () use ($existing) {
            $now = $this->clock->now();
            $this->rules->setStatus(
                $existing->id, RuleStatus::Active,
                null, null, null, $now,
            );
            $this->outbox->publish('rule_changed', $existing->groupId, [
                'rule_id' => $existing->id->uuid,
                'change'  => 'resumed',
            ]);
            return $this->rules->byId($existing->id);
        });

        $this->audit->record(new AuditEvent(
            type: 'rule_resumed',
            chargerId: null,
            groupId: $resumed->groupId,
            ruleId: $resumed->id,
            payload: [],
            occurredAt: $this->clock->now(),
        ));

        return $resumed;
    }
}
