<?php

namespace App\Domain\Rule\Strategies;

use App\Domain\Common\ChargerId;
use App\Domain\Common\Clock;
use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStrategy;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use Ramsey\Uuid\Uuid;

final class ScheduledCapStrategy implements RuleStrategy
{
    public function type(): RuleType { return RuleType::ScheduledCap; }

    public function validateParams(array $params): array
    {
        $errors = [];
        if (!isset($params['target_charger_id']) || !is_string($params['target_charger_id']) || !Uuid::isValid($params['target_charger_id'])) {
            $errors['target_charger_id'] = 'must be a valid charger UUID';
        }
        if (!isset($params['periods']) || !is_array($params['periods']) || empty($params['periods'])) {
            $errors['periods'] = 'must be a non-empty array of {from, to, amperes}';
        } else {
            foreach ($params['periods'] as $i => $p) {
                if (!is_array($p) || !isset($p['from'], $p['to'], $p['amperes'])) {
                    $errors["periods.$i"] = 'must have from, to, amperes';
                    continue;
                }
                $from = CarbonImmutable::createFromFormat(\DateTimeInterface::ATOM, $p['from']) ?: null;
                $to   = CarbonImmutable::createFromFormat(\DateTimeInterface::ATOM, $p['to'])   ?: null;
                if (!$from)               $errors["periods.$i.from"] = 'must be ISO 8601 (RFC3339) timestamp';
                if (!$to)                 $errors["periods.$i.to"]   = 'must be ISO 8601 (RFC3339) timestamp';
                if ($from && $to && $from >= $to) $errors["periods.$i"] = 'from must be strictly before to';
                if (!is_int($p['amperes']) || $p['amperes'] < 0) $errors["periods.$i.amperes"] = 'must be non-negative integer';
            }
        }
        // Per-period validation: if any failed, throw before checking overlap (overlap check needs valid periods).
        if ($errors) throw new InvalidRuleParamsException('Invalid scheduled_cap params', $errors);

        // Normalize: sort periods by 'from'.
        $periods = $params['periods'];
        usort($periods, fn($a, $b) => strcmp($a['from'], $b['from']));

        // Overlap check: with periods now sorted by from, each period's `to` must be <= next period's `from`.
        for ($i = 0; $i < count($periods) - 1; $i++) {
            if (strcmp($periods[$i]['to'], $periods[$i + 1]['from']) > 0) {
                $errors["periods.$i"] = 'overlaps with periods.' . ($i + 1);
            }
        }
        if ($errors) throw new InvalidRuleParamsException('Invalid scheduled_cap params', $errors);

        return [
            'target_charger_id' => $params['target_charger_id'],
            'periods' => $periods,
        ];
    }

    public function evaluate(Rule $rule, ResolutionContext $ctx, Clock $clock): void
    {
        $target = new ChargerId($rule->params['target_charger_id']);
        if (!isset($ctx->chargers[$target->uuid])) return;
        if ($ctx->isClaimed($target)) return;

        $now = $clock->now();
        $active = $this->findActivePeriod($rule->params['periods'], $now);
        if ($active === null) return;        // §4.5: outside any period → contribute nothing

        $charger   = $ctx->chargers[$target->uuid];
        $requested = (int) $active['amperes'];
        $allocated = min($requested, $charger->hardwareMax->value, max(0, $ctx->remainingBudget()));
        $ctx->claim($target, $allocated, $rule->id, consumesBudget: true);
    }

    public function timeBoundaries(Rule $rule): iterable
    {
        foreach ($rule->params['periods'] as $p) {
            yield CarbonImmutable::parse($p['from']);
            yield CarbonImmutable::parse($p['to']);
        }
    }

    /** @param array<int, array{from:string,to:string,amperes:int}> $periods */
    private function findActivePeriod(array $periods, CarbonImmutable $now): ?array
    {
        foreach ($periods as $p) {
            $from = CarbonImmutable::parse($p['from']);
            $to   = CarbonImmutable::parse($p['to']);
            if ($now >= $from && $now < $to) return $p;
        }
        return null;
    }
}
