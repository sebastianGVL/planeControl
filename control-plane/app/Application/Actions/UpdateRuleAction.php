<?php

namespace App\Application\Actions;

use App\Application\Actions\Inputs\UpdateRuleInput;
use App\Domain\Common\ChargerId;
use App\Domain\Common\Clock;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStrategyRegistry;
use App\Domain\State\AuditEvent;
use App\Domain\State\AuditWriter;
use App\Domain\State\OutboxRepository;
use App\Domain\State\ScheduledReconcileRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class UpdateRuleAction
{
    public function __construct(
        private ConnectionInterface $db,
        private RuleRepository $rules,
        private RuleStrategyRegistry $strategies,
        private OutboxRepository $outbox,
        private ScheduledReconcileRepository $scheduler,
        private Clock $clock,
        private AuditWriter $audit,
    ) {}

    public function execute(UpdateRuleInput $in): Rule
    {
        $existing = $this->rules->byId(new RuleId($in->ruleId));

        // Validate new params (if any) BEFORE touching the DB.
        $params = $in->params !== null
            ? $this->strategies->for($existing->type)->validateParams($in->params)
            : $existing->params;

        $updated = new Rule(
            id: $existing->id,
            groupId: $existing->groupId,
            source: $existing->source,
            type: $existing->type,
            priority: $in->priority ?? $existing->priority,
            status: $existing->status,
            params: $params,
            effectiveFrom: $in->effectiveFrom ?? $existing->effectiveFrom,
            effectiveUntil: $in->effectiveUntil ?? $existing->effectiveUntil,
            supersededAt: $existing->supersededAt,
            supersedeReason: $existing->supersedeReason,
            pausedBy: $existing->pausedBy,
            pauseReason: $existing->pauseReason,
            pausedUntil: $existing->pausedUntil,
            createdAt: $existing->createdAt,
            updatedAt: $this->clock->now(),
        );

        $updated = $this->db->transaction(function () use ($updated, $existing) {
            $this->rules->update($updated);

            $this->outbox->publish('rule_changed', $updated->groupId, [
                'rule_id' => $updated->id->uuid,
                'source'  => $updated->source,
                'type'    => $updated->type->value,
            ]);

            // Cancel previous wake-ups, re-schedule based on new params.
            $this->scheduler->cancelForRule($updated->id);
            $strategy = $this->strategies->for($updated->type);
            foreach ($strategy->timeBoundaries($updated) as $when) {
                $this->scheduler->schedule(
                    $updated->groupId, $when,
                    "rule_boundary:{$updated->id->uuid}", $updated->id,
                );
            }
            if ($updated->effectiveUntil !== null) {
                $this->scheduler->schedule(
                    $updated->groupId, $updated->effectiveUntil,
                    "rule_expiry:{$updated->id->uuid}", $updated->id,
                );
            }

            return $updated;
        });

        $this->audit->record(new AuditEvent(
            type: 'rule_updated',
            chargerId: isset($updated->params['target_charger_id'])
                ? new ChargerId($updated->params['target_charger_id'])
                : null,
            groupId: $updated->groupId,
            ruleId: $updated->id,
            payload: [
                'priority_to'        => $updated->priority,
                'effective_until_to' => $updated->effectiveUntil?->toIso8601String(),
            ],
            occurredAt: $updated->updatedAt,
        ));

        return $updated;
    }
}
