<?php

namespace App\Tests\Fakes;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleNotFoundException;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\SupersedeResult;
use Carbon\CarbonImmutable;

final class InMemoryRuleRepository implements RuleRepository
{
    /** @var array<string, Rule> ruleId.uuid => Rule */
    private array $byId = [];

    public function activeForGroup(GroupId $g): array
    {
        $rules = array_values(array_filter(
            $this->byId,
            fn(Rule $r) => $r->groupId->equals($g) && $r->supersededAt === null,
        ));
        // §5.3 step 2: DESC priority, DESC created_at.
        usort($rules, function (Rule $a, Rule $b) {
            return $b->priority <=> $a->priority
                ?: $b->createdAt <=> $a->createdAt;
        });
        return $rules;
    }

    public function byId(RuleId $id): Rule
    {
        if (!isset($this->byId[$id->uuid])) {
            throw new RuleNotFoundException("Rule not found: {$id->uuid}");
        }
        return $this->byId[$id->uuid];
    }

    public function supersedeAndInsert(Rule $new): SupersedeResult
    {
        $count = 0;
        foreach ($this->byId as $id => $r) {
            if ($r->groupId->equals($new->groupId) && $r->source === $new->source && $r->supersededAt === null) {
                $this->byId[$id] = new Rule(
                    id: $r->id, groupId: $r->groupId, source: $r->source, type: $r->type,
                    priority: $r->priority, status: $r->status, params: $r->params,
                    effectiveFrom: $r->effectiveFrom, effectiveUntil: $r->effectiveUntil,
                    supersededAt: $new->createdAt,
                    supersedeReason: 'replaced',
                    pausedBy: $r->pausedBy, pauseReason: $r->pauseReason, pausedUntil: $r->pausedUntil,
                    createdAt: $r->createdAt, updatedAt: $r->createdAt,
                );
                $count++;
            }
        }
        $this->byId[$new->id->uuid] = $new;
        return new SupersedeResult($count);
    }

    public function markPreviousObsolete(\App\Domain\Rule\Rule $newRule): int
    {
        if ($newRule->type === \App\Domain\Rule\RuleType::ScheduledCap) {
            return 0;
        }

        $newTarget = $newRule->params['target_charger_id'] ?? null;
        $count = 0;

        foreach ($this->byId as $id => $r) {
            if ($r->supersededAt !== null) continue;
            if ($r->id->uuid === $newRule->id->uuid) continue;
            if (!$r->groupId->equals($newRule->groupId)) continue;
            if ($r->type !== $newRule->type) continue;

            $oldTarget = $r->params['target_charger_id'] ?? null;
            if ($oldTarget !== $newTarget) continue;

            // LEAST(existing_until, new_until)
            $newUntil = $newRule->createdAt;
            if ($r->effectiveUntil !== null && $r->effectiveUntil < $newUntil) {
                $newUntil = $r->effectiveUntil;
            }

            $this->byId[$id] = new \App\Domain\Rule\Rule(
                id: $r->id, groupId: $r->groupId, source: $r->source, type: $r->type,
                priority: $r->priority, status: $r->status, params: $r->params,
                effectiveFrom: $r->effectiveFrom,
                effectiveUntil: $newUntil,
                supersededAt: $r->supersededAt,
                supersedeReason: $r->supersedeReason,
                pausedBy: $r->pausedBy, pauseReason: $r->pauseReason, pausedUntil: $r->pausedUntil,
                createdAt: $r->createdAt,
                updatedAt: $newRule->createdAt,
            );
            $count++;
        }

        return $count;
    }

    public function update(Rule $rule): void { $this->byId[$rule->id->uuid] = $rule; }

    public function setStatus(RuleId $id, RuleStatus $status, ?string $by, ?string $reason, ?CarbonImmutable $until, CarbonImmutable $now): void
    {
        $r = $this->byId($id);
        $this->byId[$id->uuid] = new Rule(
            id: $r->id, groupId: $r->groupId, source: $r->source, type: $r->type,
            priority: $r->priority, status: $status, params: $r->params,
            effectiveFrom: $r->effectiveFrom, effectiveUntil: $r->effectiveUntil,
            supersededAt: $r->supersededAt,
            supersedeReason: $r->supersedeReason,
            pausedBy: $by, pauseReason: $reason, pausedUntil: $until,
            createdAt: $r->createdAt, updatedAt: $now,
        );
    }

    public function softDelete(RuleId $id, CarbonImmutable $now, string $reason = 'deleted'): void
    {
        $r = $this->byId($id);
        $this->byId[$id->uuid] = new Rule(
            id: $r->id, groupId: $r->groupId, source: $r->source, type: $r->type,
            priority: $r->priority, status: $r->status, params: $r->params,
            effectiveFrom: $r->effectiveFrom, effectiveUntil: $r->effectiveUntil,
            supersededAt: $now,
            supersedeReason: $reason,
            pausedBy: $r->pausedBy, pauseReason: $r->pauseReason, pausedUntil: $r->pausedUntil,
            createdAt: $r->createdAt, updatedAt: $now,
        );
    }

    public function finalizeExpired(\Carbon\CarbonImmutable $now): array
    {
        $groupIds = [];
        foreach ($this->byId as $id => $r) {
            if ($r->supersededAt !== null) continue;

            $eol = false;
            if ($r->effectiveUntil !== null && $r->effectiveUntil <= $now) {
                $eol = true;
            } elseif ($r->type === \App\Domain\Rule\RuleType::ScheduledCap) {
                $maxTo = null;
                foreach (($r->params['periods'] ?? []) as $p) {
                    $to = \Carbon\CarbonImmutable::parse($p['to']);
                    if ($maxTo === null || $to > $maxTo) $maxTo = $to;
                }
                if ($maxTo !== null && $maxTo <= $now) $eol = true;
            }

            if ($eol) {
                $this->byId[$id] = new Rule(
                    id: $r->id, groupId: $r->groupId, source: $r->source, type: $r->type,
                    priority: $r->priority, status: $r->status, params: $r->params,
                    effectiveFrom: $r->effectiveFrom, effectiveUntil: $r->effectiveUntil,
                    supersededAt: $now,
                    supersedeReason: 'expired',
                    pausedBy: $r->pausedBy, pauseReason: $r->pauseReason, pausedUntil: $r->pausedUntil,
                    createdAt: $r->createdAt, updatedAt: $now,
                );
                $groupIds[$r->groupId->uuid] = true;
            }
        }
        return array_keys($groupIds);
    }
}
