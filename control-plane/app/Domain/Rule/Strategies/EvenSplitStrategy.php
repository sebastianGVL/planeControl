<?php

namespace App\Domain\Rule\Strategies;

use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStrategy;
use App\Domain\Rule\RuleType;

final class EvenSplitStrategy implements RuleStrategy
{
    public function type(): RuleType { return RuleType::EvenSplit; }

    public function validateParams(array $params): array
    {
        return [];   // §4.2: no params.
    }

    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void
    {
        $unclaimed = $ctx->unclaimedChargers();
        if (empty($unclaimed)) return;

        $budget = max(0, $ctx->remainingBudget());
        if ($budget === 0) {
            foreach ($unclaimed as $c) {
                $ctx->claim($c->id, 0, $rule->id, consumesBudget: false);
            }
            return;
        }

        // §5.3 pass 1: split evenly, clamp to hardware max.
        $share         = intdiv($budget, count($unclaimed));
        $firstPass     = [];     // chargerId.uuid => amperes
        $slack         = 0;
        $stillUncapped = [];     // chargerId.uuid => Charger (didn't clamp this pass)

        foreach ($unclaimed as $c) {
            $clamped = min($share, $c->hardwareMax->value);
            $firstPass[$c->id->uuid] = $clamped;
            if ($clamped < $share) {
                $slack += $share - $clamped;
            } else {
                $stillUncapped[$c->id->uuid] = $c;
            }
        }

        // §5.3 single redistribution pass — predictable, may leave slack on the table.
        if ($slack > 0 && !empty($stillUncapped)) {
            $extra = intdiv($slack, count($stillUncapped));
            foreach ($stillUncapped as $c) {
                $bonus = min($extra, $c->hardwareMax->value - $firstPass[$c->id->uuid]);
                $firstPass[$c->id->uuid] += $bonus;
            }
        }

        // Commit allocations + budget.
        $consumed = 0;
        foreach ($unclaimed as $c) {
            $amperes = $firstPass[$c->id->uuid];
            $ctx->claim($c->id, $amperes, $rule->id, consumesBudget: false);
            $consumed += $amperes;
        }
        $ctx->setRemainingBudget($ctx->remainingBudget() - $consumed);
    }

    public function timeBoundaries(Rule $rule): iterable
    {
        return [];
    }
}
