<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Domain\Value;

use DomainEngine\Library\Tests\Domain\Value\Fixture\Express;
use DomainEngine\Library\Tests\Domain\Value\Fixture\GiftWrapped;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BoolValueTest extends TestCase
{
    #[Test]
    public function valuesOfOneTypeAreEqualWhenTheirValuesAre(): void
    {
        self::assertTrue(Express::of(true)->eq(Express::of(true)));
        self::assertTrue(Express::of(true)->neq(Express::of(false)));
        self::assertFalse(Express::of(true)->eq(GiftWrapped::of(true)));
    }

    #[Test]
    public function itCombinesLikeABoolean(): void
    {
        self::assertTrue(Express::of(true)->and(GiftWrapped::of(true)));
        self::assertFalse(Express::of(true)->and(GiftWrapped::of(false)));
        self::assertTrue(Express::of(false)->or(GiftWrapped::of(true)));
        self::assertTrue(Express::of(false)->not());
    }
}
