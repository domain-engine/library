<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;

/**
 * Multi-step process whose steps are outcomes of the commands it sent (causal steps).
 * Steps read the order from the object's state, not from the event.
 */
#[Process]
final class OrderFulfilling
{
    private string $orderId = '';

    #[Start]
    public function onOrderPlaced(OrderPlaced $event): ReserveStock|Completion
    {
        if ($event->quantity < 1) {
            return new Completion();
        }

        $this->orderId = $event->orderId;

        return new ReserveStock($event->orderId, $event->quantity);
    }

    #[Step]
    public function onStockReserved(StockReserved $event): ChargePayment
    {
        return new ChargePayment($this->orderId);
    }

    #[Step]
    public function onStockUnavailable(StockUnavailable $event): Completion
    {
        return new Completion(new CancelOrder($this->orderId), new OrderRejected($this->orderId));
    }

    #[Step]
    public function onPaymentCharged(PaymentCharged $event): Completion
    {
        return new Completion(new ShipOrder($this->orderId));
    }
}
