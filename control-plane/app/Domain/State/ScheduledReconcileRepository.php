<?php

namespace App\Domain\State;

use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use Carbon\CarbonImmutable;

interface ScheduledReconcileRepository
{
    public function schedule(GroupId $g, CarbonImmutable $fireAt, string $reason, ?RuleId $sourceRuleId): void;

    /** Remove all not-yet-fired wake-ups tied to a given rule (used on rule update / supersede). */
    public function cancelForRule(RuleId $id): void;
}
