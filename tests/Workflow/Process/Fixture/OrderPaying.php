<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;

/**
 * Multi-step process with a correlated step: only the payment of its own order continues it.
 */
final class OrderPaying extends ProcessManager
{
    #[Start(correlate: 'orderId')]
    protected function onOrderPlaced(OrderPlaced $event): void
    {
        $this->send(new ChargePayment($event->orderId));
    }

    #[Step(correlate: 'orderId')]
    protected function onPaymentCharged(PaymentCharged $event): void
    {
        $this->send(new ShipOrder($event->orderId));
        $this->end();
    }
}
