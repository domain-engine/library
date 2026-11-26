<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
use RuntimeException;

/**
 * Exposes every decision through a public method, to show they are refused outside of handlers.
 */
final class DecidingOutsideOfHandlers extends ProcessManager
{
    #[Start]
    protected function onOrderPlaced(OrderPlaced $event): void
    {
    }

    #[Step]
    protected function onStockReserved(StockReserved $event): void
    {
        throw new RuntimeException('Reservation lost.');
    }

    public function sendNow(): void
    {
        $this->send(new ShipOrder('order-1'));
    }

    public function publishNow(): void
    {
        $this->publish(new OrderRejected('order-1'));
    }

    public function endNow(): void
    {
        $this->end();
    }

    public function correlateNow(): void
    {
        $this->correlate('orderId', 'order-1');
    }
}
