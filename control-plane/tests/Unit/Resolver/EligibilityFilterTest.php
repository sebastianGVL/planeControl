<?php

namespace Tests\Unit\Resolver;

use App\Domain\Resolver\EligibilityFilter;
use App\Domain\Resolver\Specifications\NotPaused;
use App\Domain\Resolver\Specifications\NotSuperseded;
use App\Domain\Resolver\Specifications\WithinEffectiveWindow;
use App\Domain\Rule\Rule;
use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class EligibilityFilterTest extends TestCase
{
    private function makeFilter(): EligibilityFilter
    {
        return new EligibilityFilter([new NotPaused(), new NotSuperseded(), new WithinEffectiveWindow()]);
    }

    public function test_active_in_window_passes(): void
    {
        $gid   = \App\Domain\Common\GroupId::generate();
        $rule  = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10]);
        $filter = $this->makeFilter();

        $this->assertSame([$rule], $filter->filter([$rule], new FakeClock()));
    }

    public function test_paused_rule_invisible(): void
    {
        $gid = \App\Domain\Common\GroupId::generate();
        $rule = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10],
            status: RuleStatus::Paused);

        $this->assertSame([], $this->makeFilter()->filter([$rule], new FakeClock()));
    }

    public function test_superseded_rule_invisible(): void
    {
        $gid = \App\Domain\Common\GroupId::generate();
        $now = CarbonImmutable::now();
        // Construct directly to set supersededAt
        $rule = new Rule(
            id: \App\Domain\Common\RuleId::generate(),
            groupId: $gid,
            source: 's',
            type: RuleType::FixedCap,
            priority: 800,
            status: RuleStatus::Active,
            params: ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10],
            effectiveFrom: null, effectiveUntil: null,
            supersededAt: $now,
            supersedeReason: null,
            pausedBy: null, pauseReason: null, pausedUntil: null,
            createdAt: $now, updatedAt: $now,
        );

        $this->assertSame([], $this->makeFilter()->filter([$rule], new FakeClock()));
    }

    public function test_before_effective_from_invisible(): void
    {
        $gid = \App\Domain\Common\GroupId::generate();
        $rule = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10],
            effectiveFrom: CarbonImmutable::parse('2026-05-11T15:00:00+00:00'));

        $clock = new FakeClock('2026-05-11T14:00:00+00:00');
        $this->assertSame([], $this->makeFilter()->filter([$rule], $clock));
    }

    public function test_after_effective_until_invisible(): void
    {
        $gid = \App\Domain\Common\GroupId::generate();
        $rule = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10],
            effectiveUntil: CarbonImmutable::parse('2026-05-11T11:00:00+00:00'));

        $clock = new FakeClock('2026-05-11T12:00:00+00:00');
        $this->assertSame([], $this->makeFilter()->filter([$rule], $clock));
    }

    public function test_within_effective_window_passes(): void
    {
        $gid = \App\Domain\Common\GroupId::generate();
        $rule = Make::rule($gid, RuleType::FixedCap, 800,
            ['target_charger_id' => \App\Domain\Common\ChargerId::generate()->uuid, 'amperes' => 10],
            effectiveFrom: CarbonImmutable::parse('2026-05-11T10:00:00+00:00'),
            effectiveUntil: CarbonImmutable::parse('2026-05-11T20:00:00+00:00'));

        $clock = new FakeClock('2026-05-11T15:00:00+00:00');
        $this->assertSame([$rule], $this->makeFilter()->filter([$rule], $clock));
    }
}
