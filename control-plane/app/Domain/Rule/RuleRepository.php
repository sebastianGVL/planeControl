<?php

namespace App\Domain\Rule;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

interface RuleRepository
{
    /**
     * Active (non-superseded) rules for this group, ordered DESC by priority
     * then DESC by created_at. Order is part of the contract — see §5.3 step 2.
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

    public function softDelete(RuleId $id, CarbonImmutable $now): void;
}
