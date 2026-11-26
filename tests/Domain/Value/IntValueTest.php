<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Domain\Value;

use DomainEngine\Library\Domain\Value\IncomparableValues;
use DomainEngine\Library\Tests\Domain\Value\Fixture\Quantity;
use DomainEngine\Library\Tests\Domain\Value\Fixture\Weight;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class IntValueTest extends TestCase
{
    #[Test]
    public function valuesOfOneTypeAreEqualWhenTheirValuesAre(): void
    {
        self::assertTrue(Quantity::of(3)->eq(Quantity::of(3)));
        self::assertTrue(Quantity::of(3)->neq(Quantity::of(4)));
    }

    #[Test]
    public function valuesOfDifferentTypesAreNeverEqual(): void
    {
        self::assertFalse(Quantity::of(3)->eq(Weight::of(3)));
        self::assertTrue(Quantity::of(3)->neq(Weight::of(3)));
    }

    #[Test]
    public function valuesOfOneTypeAreOrdered(): void
    {
        self::assertTrue(Quantity::of(4)->gt(Quantity::of(3)));
        self::assertTrue(Quantity::of(3)->lt(Quantity::of(4)));
        self::assertTrue(Quantity::of(3)->gte(Quantity::of(3)));
        self::assertTrue(Quantity::of(3)->lte(Quantity::of(3)));
        self::assertFalse(Quantity::of(3)->gt(Quantity::of(3)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function orderings(): iterable
    {
        yield 'gt' => ['gt'];
        yield 'lt' => ['lt'];
        yield 'gte' => ['gte'];
        yield 'lte' => ['lte'];
    }

    #[Test]
    #[DataProvider('orderings')]
    public function valuesOfDifferentTypesCannotBeOrdered(string $ordering): void
    {
        $this->expectException(IncomparableValues::class);
        $this->expectExceptionMessage(Quantity::class . ' cannot be compared with ' . Weight::class);

        Quantity::of(3)->{$ordering}(Weight::of(3));
    }
}
