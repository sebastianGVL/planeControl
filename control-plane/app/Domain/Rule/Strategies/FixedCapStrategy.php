<?php

namespace App\Domain\Rule\Strategies;

use App\Domain\Common\ChargerId;
use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStrategy;
use App\Domain\Rule\RuleType;
use Ramsey\Uuid\Uuid;

final class FixedCapStrategy implements RuleStrategy
{
    public function type(): RuleType { return RuleType::FixedCap; }

    public function validateParams(array $params): array
    {
        $errors = [];
        if (!isset($params['target_charger_id']) || !is_string($params['target_charger_id']) || !Uuid::isValid($params['target_charger_id'])) {
            $errors['target_charger_id'] = 'must be a valid charger UUID';
        }
        if (!isset($params['amperes']) || !is_int($params['amperes']) || $params['amperes'] < 0) {
            $errors['amperes'] = 'must be a non-negative integer';
        }
        if ($errors) {
            throw new InvalidRuleParamsException('Invalid fixed_cap params', $errors);
        }
        return ['target_charger_id' => $params['target_charger_id'], 'amperes' => $params['amperes']];
    }

    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void
    {
        $target = new ChargerId($rule->params['target_charger_id']);
        if (!isset($ctx->chargers[$target->uuid])) return;      // target not in group → skip
        if ($ctx->isClaimed($target)) return;                    // first-claim wins (§5.3)

        $charger   = $ctx->chargers[$target->uuid];
        $requested = (int) $rule->params['amperes'];
        $allocated = min($requested, $charger->hardwareMax->value, max(0, $ctx->remainingBudget()));

        $ctx->claim($target, $allocated, $rule->id, consumesBudget: true);
    }

    public function timeBoundaries(Rule $rule): iterable
    {
        return [];
    }
}
