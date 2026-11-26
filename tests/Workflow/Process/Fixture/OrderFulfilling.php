<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;

/**
 * Multi-step process whose steps are outcomes of the commands it sent (causal steps).
 * Steps read the order from the instance's state, not from the event.
 */
final class OrderFulfilling extends ProcessManager
{
    private string $orderId = '';

    #[Start]
    protected function onOrderPlaced(OrderPlaced $event): void
    {
        if ($event->quantity < 1) {
            $this->end();

            return;
        }

        $this->orderId = $event->orderId;
        $this->send(new ReserveStock($event->orderId, $event->quantity));
    }

    #[Step]
    protected function onStockReserved(StockReserved $event): void
    {
        $this->send(new ChargePayment($this->orderId));
    }

    #[Step]
    protected function onStockUnavailable(StockUnavailable $event): void
    {
        $this->send(new CancelOrder($this->orderId));
        $this->publish(new OrderRejected($this->orderId));
        $this->end();
    }

    #[Step]
    protected function onPaymentCharged(PaymentCharged $event): void
    {
        $this->send(new ShipOrder($this->orderId));
        $this->end();
    }
}
