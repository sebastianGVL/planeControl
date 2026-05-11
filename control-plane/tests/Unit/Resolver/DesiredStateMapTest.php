<?php

namespace Tests\Unit\Resolver;

use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\RuleId;
use App\Domain\Resolver\Allocation;
use App\Domain\Resolver\DesiredStateMap;
use PHPUnit\Framework\TestCase;

final class DesiredStateMapTest extends TestCase
{
    public function test_get_returns_allocation(): void
    {
        $cid = ChargerId::generate();
        $rid = RuleId::generate();
        $map = new DesiredStateMap([$cid->uuid => new Allocation(new Amperes(20), $rid)]);

        $alloc = $map->get($cid);
        $this->assertSame(20, $alloc->amperes->value);
        $this->assertTrue($alloc->sourceRuleId?->equals($rid));
    }

    public function test_get_throws_when_absent(): void
    {
        $map = new DesiredStateMap([]);
        $this->expectException(\OutOfBoundsException::class);
        $map->get(ChargerId::generate());
    }

    public function test_all_returns_keyed_array(): void
    {
        $c1 = ChargerId::generate();
        $c2 = ChargerId::generate();
        $map = new DesiredStateMap([
            $c1->uuid => new Allocation(new Amperes(5), null),
            $c2->uuid => new Allocation(new Amperes(10), null),
        ]);
        $all = $map->all();
        $this->assertCount(2, $all);
        $this->assertArrayHasKey($c1->uuid, $all);
    }

    public function test_equals_compares_by_amperes_and_source_rule(): void
    {
        $c = ChargerId::generate();
        $r = RuleId::generate();
        $a = new DesiredStateMap([$c->uuid => new Allocation(new Amperes(5), $r)]);
        $b = new DesiredStateMap([$c->uuid => new Allocation(new Amperes(5), $r)]);
        $diffAmps = new DesiredStateMap([$c->uuid => new Allocation(new Amperes(6), $r)]);
        $diffSrc  = new DesiredStateMap([$c->uuid => new Allocation(new Amperes(5), RuleId::generate())]);

        $this->assertTrue($a->equals($b));
        $this->assertFalse($a->equals($diffAmps));
        $this->assertFalse($a->equals($diffSrc));
    }
}
