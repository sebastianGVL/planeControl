<?php

namespace Tests\Unit\Rule\Strategies;

use App\Domain\Resolver\ResolutionContext;
use App\Domain\Rule\RuleType;
use App\Domain\Rule\Strategies\EvenSplitStrategy;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Common\FakeClock;
use Tests\Unit\TestSupport\Make;

final class EvenSplitStrategyTest extends TestCase
{
    public function test_type(): void
    {
        $this->assertSame(RuleType::EvenSplit, (new EvenSplitStrategy())->type());
    }

    public function test_no_params_validates_to_empty_array(): void
    {
        $this->assertSame([], (new EvenSplitStrategy())->validateParams([]));
        $this->assertSame([], (new EvenSplitStrategy())->validateParams(['ignored' => true]));
    }

    public function test_splits_budget_evenly_across_unclaimed(): void
    {
        $g  = Make::group(60);
        $a  = Make::charger($g->id, 32);
        $b  = Make::charger($g->id, 32);
        $c  = Make::charger($g->id, 32);
        $ctx = new ResolutionContext($g, [
            $a->id->uuid => $a, $b->id->uuid => $b, $c->id->uuid => $c,
        ]);
        $rule = Make::rule($g->id, RuleType::EvenSplit, 0);

        (new EvenSplitStrategy())->evaluate($rule, $ctx, new FakeClock());

        // 60 / 3 = 20 each
        $this->assertSame(20, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(20, $ctx->result()->get($b->id)->amperes->value);
        $this->assertSame(20, $ctx->result()->get($c->id)->amperes->value);
        $this->assertSame(0, $ctx->remainingBudget());
    }

    public function test_clamps_to_hardware_max_and_redistributes_once(): void
    {
        // §5.3: redistribute leftover from clamped chargers to uncapped ones, ONCE.
        $g  = Make::group(200);
        $a  = Make::charger($g->id, hwMax: 16);
        $b  = Make::charger($g->id, hwMax: 200);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a, $b->id->uuid => $b]);
        $rule = Make::rule($g->id, RuleType::EvenSplit, 0);

        (new EvenSplitStrategy())->evaluate($rule, $ctx, new FakeClock());

        // First pass: 100 each. a clamped to 16, slack = 84.
        // Redistribute: b uncapped → b = 100 + 84 = 184. Final budget remaining = 0.
        $this->assertSame(16, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(184, $ctx->result()->get($b->id)->amperes->value);
        $this->assertSame(0, $ctx->remainingBudget());
    }

    public function test_single_pass_may_leave_slack_with_chained_clamps(): void
    {
        // §5.3: "Single redistribution pass — predictable, may leave slack on the table".
        // a hw=16 (clamps both rounds), b hw=10 (clamps both rounds), c uncapped.
        $g  = Make::group(120);
        $a  = Make::charger($g->id, 16);
        $b  = Make::charger($g->id, 10);
        $c  = Make::charger($g->id, 200);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a, $b->id->uuid => $b, $c->id->uuid => $c]);
        $rule = Make::rule($g->id, RuleType::EvenSplit, 0);

        (new EvenSplitStrategy())->evaluate($rule, $ctx, new FakeClock());

        // Pass 1: 120/3 = 40 each. a clamped to 16 (slack 24), b clamped to 10 (slack 30).
        //   total slack = 54, c stays at 40 so far.
        // Pass 2 (single redistribution): 54 leftover into 1 uncapped charger (c).
        //   c = 40 + 54 = 94. a and b stay clamped; we DO NOT re-redistribute their slack.
        $this->assertSame(16, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(10, $ctx->result()->get($b->id)->amperes->value);
        $this->assertSame(94, $ctx->result()->get($c->id)->amperes->value);
    }

    public function test_skips_chargers_already_claimed(): void
    {
        $g  = Make::group(60);
        $a  = Make::charger($g->id, 32);
        $b  = Make::charger($g->id, 32);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a, $b->id->uuid => $b]);
        $ctx->claim($a->id, 10, null, consumesBudget: true);  // 50 left after this

        $rule = Make::rule($g->id, RuleType::EvenSplit, 0);
        (new EvenSplitStrategy())->evaluate($rule, $ctx, new FakeClock());

        // Only b is unclaimed; gets the remaining 50 (clamped to 32 → 32, 18 slack lost).
        $this->assertSame(10, $ctx->result()->get($a->id)->amperes->value);  // unchanged
        $this->assertSame(32, $ctx->result()->get($b->id)->amperes->value);
    }

    public function test_no_unclaimed_chargers_is_noop(): void
    {
        $g  = Make::group(100);
        $a  = Make::charger($g->id, 32);
        $ctx = new ResolutionContext($g, [$a->id->uuid => $a]);
        $ctx->claim($a->id, 10, null, consumesBudget: true);

        $rule = Make::rule($g->id, RuleType::EvenSplit, 0);
        (new EvenSplitStrategy())->evaluate($rule, $ctx, new FakeClock());

        $this->assertSame(10, $ctx->result()->get($a->id)->amperes->value);
        $this->assertSame(90, $ctx->remainingBudget());
    }
}
