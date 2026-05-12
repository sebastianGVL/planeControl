<?php

namespace App\Domain\Resolver;

use App\Domain\Charger\ChargerRepository;
use App\Domain\Common\Clock;
use App\Domain\Common\GroupId;
use App\Domain\Group\GroupRepository;
use App\Domain\Rule\RuleRepository;
use App\Domain\Rule\RuleStrategyRegistry;

/**
 * Chain-of-Responsibility driver over RuleStrategy implementations.
 * For each group: collect active eligible rules in priority order, then let
 * each strategy mutate a shared ResolutionContext. First-claim-wins per §5.3.
 *
 * The output (DesiredStateMap) is a pure value — no I/O. Persistence and
 * work-queue signaling are the Application layer's job (`ResolveGroupAction`).
 */
final class Resolver
{
    public function __construct(
        private readonly RuleRepository $rules,
        private readonly ChargerRepository $chargers,
        private readonly GroupRepository $groups,
        private readonly EligibilityFilter $filter,
        private readonly RuleStrategyRegistry $strategies,
        private readonly Clock $clock,
    ) {}

    public function resolve(GroupId $groupId): DesiredStateMap
    {
        $group    = $this->groups->get($groupId);
        $chargers = $this->chargers->forGroup($groupId);
        $rules    = $this->rules->activeForGroup($groupId);
        $eligible = $this->filter->filter($rules, $this->clock);

        $ctx = new ResolutionContext($group, $chargers);
        foreach ($eligible as $rule) {
            $this->strategies->for($rule->type)->evaluate($rule, $ctx, $this->clock);
        }
        return $ctx->result();
    }
}
