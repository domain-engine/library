<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Domain\Value;

use DomainEngine\Library\Domain\Value\IncomparableValues;
use DomainEngine\Library\Tests\Domain\Value\Fixture\Currency;
use DomainEngine\Library\Tests\Domain\Value\Fixture\Sku;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StringValueTest extends TestCase
{
    #[Test]
    public function valuesOfOneTypeAreEqualWhenTheirValuesAre(): void
    {
        self::assertTrue(Sku::of('A-1')->eq(Sku::of('A-1')));
        self::assertTrue(Sku::of('A-1')->neq(Sku::of('A-2')));
        self::assertFalse(Sku::of('EUR')->eq(Currency::of('EUR')));
    }

    #[Test]
    public function valuesOfOneTypeAreOrderedAlphabetically(): void
    {
        self::assertTrue(Sku::of('B')->gt(Sku::of('A')));
        self::assertTrue(Sku::of('A')->lt(Sku::of('B')));
        self::assertTrue(Sku::of('A')->gte(Sku::of('A')));
        self::assertTrue(Sku::of('A')->lte(Sku::of('A')));
    }

    #[Test]
    public function numericLookingValuesAreOrderedAlphabeticallyToo(): void
    {
        self::assertTrue(Sku::of('10')->lt(Sku::of('9')));
        self::assertTrue(Sku::of('10a')->lt(Sku::of('9a')));
        self::assertTrue(Sku::of('1e3')->lt(Sku::of('999')));
        self::assertFalse(Sku::of('0010')->gte(Sku::of('10')));
        self::assertTrue(Sku::of('0010')->lte(Sku::of('10')));
        self::assertFalse(Sku::of('10')->lte(Sku::of('0010')));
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

        Sku::of('EUR')->{$ordering}(Currency::of('EUR'));
    }

    #[Test]
    public function itAnswersQuestionsAboutItsText(): void
    {
        $sku = Sku::of('SHOE-42-RED');

        self::assertTrue(Sku::of('')->isEmpty());
        self::assertTrue($sku->contains('42'));
        self::assertTrue($sku->startsWith('SHOE'));
        self::assertTrue($sku->endsWith('RED'));
        self::assertFalse($sku->isEmpty());
    }
}
