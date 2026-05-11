<?php

namespace Tests\Unit\Common;

use App\Domain\Common\Amperes;
use App\Domain\Common\Exceptions\InvalidAmperesException;
use PHPUnit\Framework\TestCase;

final class AmperesTest extends TestCase
{
    public function test_constructs_with_non_negative_integer(): void
    {
        $this->assertSame(0,  (new Amperes(0))->value);
        $this->assertSame(32, (new Amperes(32))->value);
    }

    public function test_rejects_negative_values(): void
    {
        $this->expectException(InvalidAmperesException::class);
        new Amperes(-1);
    }

    public function test_min_returns_the_smaller(): void
    {
        $a = new Amperes(10);
        $b = new Amperes(20);
        $this->assertSame(10, $a->min($b)->value);
        $this->assertSame(10, $b->min($a)->value);
    }

    public function test_is_zero(): void
    {
        $this->assertTrue((new Amperes(0))->isZero());
        $this->assertFalse((new Amperes(1))->isZero());
    }

    public function test_equality_by_value(): void
    {
        $this->assertTrue((new Amperes(15))->equals(new Amperes(15)));
        $this->assertFalse((new Amperes(15))->equals(new Amperes(16)));
    }
}
