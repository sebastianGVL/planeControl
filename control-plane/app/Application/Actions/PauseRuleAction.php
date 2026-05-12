<?php

namespace App\Application\Actions;

use App\Application\Actions\Inputs\PauseRuleInput;
use App\Domain\Common\Clock;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStatus;
use App\Domain\State\OutboxRepository;
use Illuminate\Database\ConnectionInterface;

final readonly class PauseRuleAction
{
    public function __construct(
        private ConnectionInterface $db,
        private RuleRepository $rules,
        private OutboxRepository $outbox,
        private Clock $clock,
    ) {}

    public function execute(PauseRuleInput $in): Rule
    {
        $existing = $this->rules->byId(new RuleId($in->ruleId));

        // §6.4 idempotency: already-paused → return without writing.
        if ($existing->status === RuleStatus::Paused) {
            return $existing;
        }

        return $this->db->transaction(function () use ($existing, $in) {
            $now = $this->clock->now();
            $this->rules->setStatus(
                $existing->id, RuleStatus::Paused,
                $in->by, $in->reason, $in->until, $now,
            );
            $this->outbox->publish('rule_changed', $existing->groupId, [
                'rule_id' => $existing->id->uuid,
                'change'  => 'paused',
            ]);
            return $this->rules->byId($existing->id);
        });
    }
}
