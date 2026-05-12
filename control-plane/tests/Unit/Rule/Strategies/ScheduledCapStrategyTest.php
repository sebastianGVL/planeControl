<?php

namespace Tests\Unit\Rule\Strategies;

use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\Exceptions\InvalidRuleParamsException;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\ScheduledCapStrategy;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class ScheduledCapStrategyTest extends TestCase
{
    public function test_type(): void
    {
        $this->assertSame(RuleType::ScheduledCap, (new ScheduledCapStrategy())->type());
    }

    public function test_validates_params(): void
    {
        $s = new ScheduledCapStrategy();
        $this->expectException(InvalidRuleParamsException::class);
        $s->validateParams(['target_charger_id' => 'not-a-uuid', 'periods' => []]);
    }

    public function test_active_period_caps_target(): void
    {
        $g     = Make::group(200);
        $a     = Make::charger($g->id, 32);
        $rule  = Make::rule($g->id, RuleType::ScheduledCap, 500, [
            'target_charger_id' => $a->id->uuid,
            'periods' => [[
                'from'    => '2026-05-11T10:00:00+00:00',
                'to'      => '2026-05-11T12:00:00+00:00',
                'amperes' => 5,
            ]],
        ]);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);
        $clock = new FakeClock('2026-05-11T11:00:00+00:00');

        (new ScheduledCapStrategy())->evaluate($rule, $ctx, $clock);

        $this->assertSame(5, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(195, $ctx->remainingBudget());
    }

    public function test_outside_any_period_is_noop(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $rule = Make::rule($g->id, RuleType::ScheduledCap, 500, [
            'target_charger_id' => $a->id->uuid,
            'periods' => [[
                'from' => '2026-05-11T10:00:00+00:00',
                'to'   => '2026-05-11T12:00:00+00:00',
                'amperes' => 5,
            ]],
        ]);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);
        $clock = new FakeClock('2026-05-11T13:00:00+00:00');

        (new ScheduledCapStrategy())->evaluate($rule, $ctx, $clock);

        // No claim — charger keeps default (hardware max), priority did NOT consume.
        $this->assertSame(32, $ctx->result()->get($a->id)->amperes->value);
        $this->assertFalse($ctx->isClaimed($a->id));
        $this->assertSame(200, $ctx->remainingBudget());
    }

    public function test_finds_period_among_many(): void
    {
        $g    = Make::group(200);
        $a    = Make::charger($g->id, 32);
        $rule = Make::rule($g->id, RuleType::ScheduledCap, 500, [
            'target_charger_id' => $a->id->uuid,
            'periods' => [
                ['from' => '2026-05-11T08:00:00+00:00', 'to' => '2026-05-11T10:00:00+00:00', 'amperes' => 3],
                ['from' => '2026-05-11T14:00:00+00:00', 'to' => '2026-05-11T16:00:00+00:00', 'amperes' => 7],
            ],
        ]);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);

        $clockIn  = new FakeClock('2026-05-11T15:00:00+00:00');
        (new ScheduledCapStrategy())->evaluate($rule, $ctx, $clockIn);
        $this->assertSame(7, $ctx->result()->get($a->id)->amperes->value);
    }

    public function test_validates_rejects_overlapping_periods(): void
    {
        $cid = \App\Domain\Common\ChargerId::generate()->uuid;
        $this->expectException(InvalidRuleParamsException::class);
        (new ScheduledCapStrategy())->validateParams([
            'target_charger_id' => $cid,
            'periods' => [
                ['from' => '2026-05-11T08:00:00+00:00', 'to' => '2026-05-11T11:00:00+00:00', 'amperes' => 3],
                ['from' => '2026-05-11T10:00:00+00:00', 'to' => '2026-05-11T12:00:00+00:00', 'amperes' => 5],
            ],
        ]);
    }

    public function test_time_boundaries_yields_every_from_and_to(): void
    {
        $rule = Make::rule(Make::group(100)->id, RuleType::ScheduledCap, 500, [
            'target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid,
            'periods' => [
                ['from' => '2026-05-11T08:00:00+00:00', 'to' => '2026-05-11T10:00:00+00:00', 'amperes' => 3],
                ['from' => '2026-05-11T14:00:00+00:00', 'to' => '2026-05-11T16:00:00+00:00', 'amperes' => 7],
            ],
        ]);
        $boundaries = iterator_to_array((new ScheduledCapStrategy())->timeBoundaries($rule));
        $this->assertCount(4, $boundaries);
        $this->assertEquals(CarbonImmutable::parse('2026-05-11T08:00:00+00:00'), $boundaries[0]);
        $this->assertEquals(CarbonImmutable::parse('2026-05-11T16:00:00+00:00'), end($boundaries));
    }
}
