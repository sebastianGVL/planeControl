<?php

namespace Tests\Unit\Resolver;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use App\Domain\Resolver\Allocation;
use App\Domain\Resolver\DesiredStateDiff;
use App\Domain\Resolver\DesiredStateMap;
use App\Domain\State\DesiredStateRow;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class DesiredStateDiffTest extends TestCase
{
    public function test_empty_diff_when_both_empty(): void
    {
        $diff = DesiredStateDiff::between([], new DesiredStateMap([]));
        $this->assertSame([], $diff->changedChargers());
    }

    public function test_all_chargers_changed_when_old_is_empty(): void
    {
        $c1 = ChargerId::generate();
        $c2 = ChargerId::generate();
        $new = new DesiredStateMap([
            $c1->uuid => new Allocation(new Amperes(10), null),
            $c2->uuid => new Allocation(new Amperes(20), null),
        ]);
        $diff = DesiredStateDiff::between([], $new);
        $this->assertSame([$c1->uuid, $c2->uuid], $this->ids($diff->changedChargers()));
    }

    public function test_unchanged_chargers_are_excluded(): void
    {
        $c1 = ChargerId::generate();
        $c2 = ChargerId::generate();
        $rid = RuleId::generate();
        $old = [
            $c1->uuid => new DesiredStateRow($c1, new Amperes(10), $rid, CarbonImmutable::now()),
            $c2->uuid => new DesiredStateRow($c2, new Amperes(20), $rid, CarbonImmutable::now()),
        ];
        $new = new DesiredStateMap([
            $c1->uuid => new Allocation(new Amperes(10), $rid),     // unchanged
            $c2->uuid => new Allocation(new Amperes(25), $rid),     // changed
        ]);
        $diff = DesiredStateDiff::between($old, $new);
        $this->assertSame([$c2->uuid], $this->ids($diff->changedChargers()));
    }

    public function test_source_rule_change_with_same_amperes_is_still_a_change(): void
    {
        // Attribution matters — the resolver may swap which rule won without
        // changing the amperage. We still record the change so audit reflects it.
        $c = ChargerId::generate();
        $rule1 = RuleId::generate();
        $rule2 = RuleId::generate();
        $old = [
            $c->uuid => new DesiredStateRow($c, new Amperes(10), $rule1, CarbonImmutable::now()),
        ];
        $new = new DesiredStateMap([
            $c->uuid => new Allocation(new Amperes(10), $rule2),
        ]);
        $diff = DesiredStateDiff::between($old, $new);
        $this->assertSame([$c->uuid], $this->ids($diff->changedChargers()));
    }

    public function test_charger_removed_from_new_is_not_in_changed_set(): void
    {
        // Edge case: charger existed in old but doesn't appear in new (charger was deleted
        // from the group). We don't try to signal anything; the cascade already removed
        // the desired_states row via FK.
        $c = ChargerId::generate();
        $old = [
            $c->uuid => new DesiredStateRow($c, new Amperes(10), null, CarbonImmutable::now()),
        ];
        $diff = DesiredStateDiff::between($old, new DesiredStateMap([]));
        $this->assertSame([], $this->ids($diff->changedChargers()));
    }

    /** @param ChargerId[] $ids */
    private function ids(array $ids): array
    {
        return array_map(fn(ChargerId $i) => $i->uuid, $ids);
    }
}
