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

final class ExcludeStrategy implements RuleStrategy
{
    public function type(): RuleType { return RuleType::Exclude; }

    public function validateParams(array $params): array
    {
        if (!isset($params['target_charger_id']) || !is_string($params['target_charger_id']) || !Uuid::isValid($params['target_charger_id'])) {
            throw new InvalidRuleParamsException('Invalid exclude params', [
                'target_charger_id' => 'must be a valid charger UUID',
            ]);
        }
        return ['target_charger_id' => $params['target_charger_id']];
    }

    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void
    {
        $target = new ChargerId($rule->params['target_charger_id']);
        if (!isset($ctx->chargers[$target->uuid])) return;
        if ($ctx->isClaimed($target)) return;

        // §4.3: target → 0, budget unchanged.
        $ctx->claim($target, 0, $rule->id, consumesBudget: false);
    }

    public function timeBoundaries(Rule $rule): iterable
    {
        return [];
    }
}
