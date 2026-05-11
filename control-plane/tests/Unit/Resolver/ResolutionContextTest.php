<?php

namespace Tests\Unit\Resolver;

use App\Domain\Charger\Charger;
use App\Domain\Common\Amperes;
use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use App\Domain\Group\Group;
use App\Domain\Resolver\ResolutionContext;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class ResolutionContextTest extends TestCase
{
    private function group(int $maxAmperes): Group
    {
        return Group::new(GroupId::generate(), 'G', new Amperes($maxAmperes), CarbonImmutable::now());
    }

    private function charger(GroupId $gid, int $hwMax): Charger
    {
        $now = CarbonImmutable::now();
        return new Charger(
            id: ChargerId::generate(),
            groupId: $gid,
            name: 'C',
            externalId: 'ext-'.bin2hex(random_bytes(4)),
            hardwareMax: new Amperes($hwMax),
            confirmationRequired: false,
            createdAt: $now, updatedAt: $now,
        );
    }

    public function test_initial_state_defaults_every_charger_to_hardware_max(): void
    {
        $g  = $this->group(200);
        $a  = $this->charger($g->id, 32);
        $b  = $this->charger($g->id, 16);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a, $b->id->uuid => $b]);

        $result = $ctx->result();
        $this->assertSame(32, $result->get($a->id)->amperes->value);
        $this->assertSame(16, $result->get($b->id)->amperes->value);
        $this->assertNull($result->get($a->id)->sourceRuleId);
        $this->assertSame(200, $ctx->remainingBudget());
    }

    public function test_claim_consuming_budget_subtracts_and_marks_claimed(): void
    {
        $g  = $this->group(200);
        $a  = $this->charger($g->id, 32);
        $b  = $this->charger($g->id, 32);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a, $b->id->uuid => $b]);

        $rid = RuleId::generate();
        $ctx->claim($a->id, 20, $rid, consumesBudget: true);

        $this->assertTrue($ctx->isClaimed($a->id));
        $this->assertFalse($ctx->isClaimed($b->id));
        $this->assertSame(180, $ctx->remainingBudget());
        $this->assertSame(20, $ctx->result()->get($a->id)->amperes->value);
        $this->assertTrue($ctx->result()->get($a->id)->sourceRuleId?->equals($rid));
    }

    public function test_claim_not_consuming_budget_keeps_budget_for_others(): void
    {
        $g   = $this->group(200);
        $a   = $this->charger($g->id, 32);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);

        // Exclude semantics — §4.3, §5.3, §S5: target -> 0, budget unchanged.
        $ctx->claim($a->id, 0, RuleId::generate(), consumesBudget: false);
        $this->assertSame(200, $ctx->remainingBudget());
        $this->assertSame(0, $ctx->result()->get($a->id)->amperes->value);
    }

    public function test_claiming_twice_throws(): void
    {
        $g   = $this->group(100);
        $a   = $this->charger($g->id, 32);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);
        $ctx->claim($a->id, 10, null, consumesBudget: true);

        $this->expectException(\LogicException::class);
        $ctx->claim($a->id, 5, null, consumesBudget: true);
    }

    public function test_unclaimed_chargers_returns_only_unclaimed(): void
    {
        $g  = $this->group(100);
        $a  = $this->charger($g->id, 32);
        $b  = $this->charger($g->id, 32);
        $c  = $this->charger($g->id, 32);
        $ctx = new ResolutionContext($g, [
            $a->id->uuid => $a, $b->id->uuid => $b, $c->id->uuid => $c,
        ]);
        $ctx->claim($b->id, 16, null, consumesBudget: true);

        $unclaimed = $ctx->unclaimedChargers();
        $ids = array_map(fn(Charger $c) => $c->id->uuid, $unclaimed);
        $this->assertContains($a->id->uuid, $ids);
        $this->assertContains($c->id->uuid, $ids);
        $this->assertNotContains($b->id->uuid, $ids);
    }
}
