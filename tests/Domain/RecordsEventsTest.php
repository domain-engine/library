<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Domain;

use DomainEngine\Library\Tests\Domain\Fixture\Stock;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockUnavailable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RecordsEventsTest extends TestCase
{
    #[Test]
    public function anAggregateReleasesTheEventsItRecordedInOrder(): void
    {
        $stock = new Stock(available: 3);

        $stock->reserve('order-1', 2);
        $stock->reserve('order-2', 2);

        self::assertEquals(
            [new StockReserved('order-1'), new StockUnavailable('order-2')],
            $stock->releaseEvents(),
        );
    }

    #[Test]
    public function releasedEventsAreHandedOverOnlyOnce(): void
    {
        $stock = new Stock(available: 3);
        $stock->reserve('order-1', 1);
        $stock->releaseEvents();

        self::assertSame([], $stock->releaseEvents());
    }
}
