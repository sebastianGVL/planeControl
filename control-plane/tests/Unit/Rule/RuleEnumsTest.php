<?php

namespace Tests\Unit\Rule;

use App\Domain\Rule\RuleStatus;
use App\Domain\Rule\RuleType;
use PHPUnit\Framework\TestCase;

final class RuleEnumsTest extends TestCase
{
    public function test_rule_type_values(): void
    {
        $this->assertSame('fixed_cap',     RuleType::FixedCap->value);
        $this->assertSame('even_split',    RuleType::EvenSplit->value);
        $this->assertSame('exclude',       RuleType::Exclude->value);
        $this->assertSame('reserve',       RuleType::Reserve->value);
        $this->assertSame('scheduled_cap', RuleType::ScheduledCap->value);
    }

    public function test_rule_type_count_matches_spec(): void
    {
        // §4 — five rule types, no more.
        $this->assertCount(5, RuleType::cases());
    }

    public function test_rule_status_values(): void
    {
        $this->assertSame('active', RuleStatus::Active->value);
        $this->assertSame('paused', RuleStatus::Paused->value);
    }
}
