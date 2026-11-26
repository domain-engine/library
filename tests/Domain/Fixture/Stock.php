<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Domain\Fixture;

use DomainEngine\Library\Domain\AggregateRoot;
use DomainEngine\Library\Domain\RecordsEvents;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockUnavailable;

final class Stock implements AggregateRoot
{
    use RecordsEvents;

    public function __construct(
        private int $available,
    ) {
    }

    public function reserve(string $orderId, int $quantity): void
    {
        if ($quantity > $this->available) {
            $this->recordThat(new StockUnavailable($orderId));

            return;
        }

        $this->available -= $quantity;
        $this->recordThat(new StockReserved($orderId));
    }
}
