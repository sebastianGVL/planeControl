<?php

namespace Tests\Unit\Common;

use App\Domain\Common\ChargerId;
use App\Domain\Common\GroupId;
use App\Domain\Common\RuleId;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class IdTest extends TestCase
{
    /** @return iterable<string, array{class-string<\stringable>}> */
    public static function idClasses(): iterable
    {
        yield 'GroupId'   => [GroupId::class];
        yield 'ChargerId' => [ChargerId::class];
        yield 'RuleId'    => [RuleId::class];
    }

    /**
     * @dataProvider idClasses
     * @param class-string $class
     */
    public function test_accepts_valid_uuid(string $class): void
    {
        $uuid = Uuid::uuid4()->toString();
        $id   = new $class($uuid);
        $this->assertSame($uuid, $id->uuid);
    }

    /**
     * @dataProvider idClasses
     * @param class-string $class
     */
    public function test_rejects_invalid_uuid(string $class): void
    {
        $this->expectException(InvalidArgumentException::class);
        new $class('not-a-uuid');
    }

    /**
     * @dataProvider idClasses
     * @param class-string $class
     */
    public function test_equality(string $class): void
    {
        $uuid = Uuid::uuid4()->toString();
        $a = new $class($uuid);
        $b = new $class($uuid);
        $c = new $class(Uuid::uuid4()->toString());
        $this->assertTrue($a->equals($b));
        $this->assertFalse($a->equals($c));
    }

    public function test_generate_creates_new_uuid(): void
    {
        $a = GroupId::generate();
        $b = GroupId::generate();
        $this->assertNotSame($a->uuid, $b->uuid);
        $this->assertTrue(Uuid::isValid($a->uuid));
    }
}
