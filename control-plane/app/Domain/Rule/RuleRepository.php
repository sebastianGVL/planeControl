<?php

namespace App\Domain\Rule;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

interface RuleRepository
{
    /**
     * Returns rules where `superseded_at IS NULL` for this group, ordered
     * DESC by priority, then DESC by created_at for ties (§5.3 step 2).
     *
     * Paused rules ARE included — eligibility (paused, time window, etc.)
     * is the responsibility of `EligibilityFilter`, not the repository.
     * Implementations must NOT pre-filter on `status`; the partial index
     * on (group_id, source) WHERE superseded_at IS NULL is the only store-side filter.
     *
     * @return Rule[]
     */
    public function activeForGroup(GroupId $g): array;

    public function byId(RuleId $id): Rule;

    /**
     * §6.2: in one transaction, supersede any existing active rule with the
     * same (group, source) AND insert this new rule. The store enforces
     * uniqueness via the partial unique index (§6.1).
     *
     * @throws ConcurrentRuleWriteException on store-level uniqueness violation.
     */
    public function supersedeAndInsert(Rule $new): SupersedeResult;

    public function update(Rule $rule): void;

    public function setStatus(
        RuleId $id,
        RuleStatus $status,
        ?string $by,
        ?string $reason,
        ?CarbonImmutable $until,
        CarbonImmutable $now,
    ): void;

    public function softDelete(RuleId $id, CarbonImmutable $now, string $reason = 'deleted'): void;

    /**
     * Finalize all rules whose end-of-life has passed:
     *   - effective_until <= now
     *   - OR (type='scheduled_cap' AND max(periods.to) <= now)
     * Stamps superseded_at and supersede_reason='expired'.
     * Idempotent: rules already superseded are not touched.
     *
     * @return int number of rules finalized
     */
    public function finalizeExpired(CarbonImmutable $now): int;
}
