<?php

namespace App\Domain\Rule;

use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use Carbon\CarbonImmutable;

interface RuleStrategy
{
    public function type(): RuleType;

    /**
     * Validate & normalize the type-specific params from JSON input.
     *
     * @param array<string, mixed> $params raw input
     * @return array<string, mixed> validated/normalized
     * @throws \App\Domain\Rule\Exceptions\InvalidRuleParamsException
     */
    public function validateParams(array $params): array;

    /**
     * Mutate the context per this rule's directive (§5.3).
     * MUST be a no-op if the rule cannot apply at the current clock time
     * (e.g. ScheduledCap outside any period).
     */
    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void;

    /**
     * Time boundaries at which the resolver must re-run (§6.6).
     * Yield CarbonImmutable values for every threshold relevant to THIS rule
     * (e.g. every period from/to for a scheduled cap).
     *
     * @return iterable<CarbonImmutable>
     */
    public function timeBoundaries(Rule $rule): iterable;
}
