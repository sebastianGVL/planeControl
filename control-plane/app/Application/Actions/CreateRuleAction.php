<?php

namespace App\Application\Actions;

use App\Application\Actions\Inputs\CreateRuleInput;
use App\Domain\Common\ChargerId;
use App\Domain\Common\Clock;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStrategyRegistry;
use App\Domain\State\AuditEvent;
use App\Domain\State\AuditWriter;
use App\Domain\State\OutboxRepository;
use App\Domain\State\ScheduledReconcileRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class CreateRuleAction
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

    public function execute(CreateRuleInput $in): Rule
    {
        // 1) Validate + normalize params via the type's strategy.
        //    Throws InvalidRuleParamsException — outside the transaction so a bad
        //    request doesn't even attempt a write.
        $normalized = $this->strategies->for($in->type)->validateParams($in->params);

        $rule = Rule::new(
            id: RuleId::generate(),
            groupId: new GroupId($in->groupId),
            source: $in->source,
            type: $in->type,
            priority: $in->priority,
            params: $normalized,
            effectiveFrom: $in->effectiveFrom,
            effectiveUntil: $in->effectiveUntil,
            now: $this->clock->now(),
        );

        $rule = $this->db->transaction(function () use ($rule) {
            // 2) supersede-then-insert atomically (§6.2)
            $this->rules->supersedeAndInsert($rule);
            $this->rules->markPreviousObsolete($rule);

            // 3) outbox row in same tx (§7.2 invariant)
            $this->outbox->publish('rule_changed', $rule->groupId, [
                'rule_id' => $rule->id->uuid,
                'source'  => $rule->source,
                'type'    => $rule->type->value,
            ]);

            // 4) schedule durable wake-ups (§6.6)
            $strategy = $this->strategies->for($rule->type);
            foreach ($strategy->timeBoundaries($rule) as $when) {
                $this->scheduler->schedule(
                    $rule->groupId,
                    $when,
                    "rule_boundary:{$rule->id->uuid}",
                    $rule->id,
                );
            }
            if ($rule->effectiveUntil !== null) {
                $this->scheduler->schedule(
                    $rule->groupId,
                    $rule->effectiveUntil,
                    "rule_expiry:{$rule->id->uuid}",
                    $rule->id,
                );
            }

            return $rule;
        });

        $this->audit->record(new AuditEvent(
            type: 'rule_created',
            chargerId: isset($rule->params['target_charger_id'])
                ? new ChargerId($rule->params['target_charger_id'])
                : null,
            groupId: $rule->groupId,
            ruleId: $rule->id,
            payload: [
                'type'     => $rule->type->value,
                'source'   => $rule->source,
                'priority' => $rule->priority,
            ],
            occurredAt: $rule->createdAt,
        ));

        return $rule;
    }
}
