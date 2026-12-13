<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;

/**
 * Multi-step process with a correlated step: only the payment of its own order continues it.
 */
#[Process]
final class OrderPaying
{
    #[Start(correlate: 'orderId')]
    public function onOrderPlaced(OrderPlaced $event): ChargePayment
    {
        return new ChargePayment($event->orderId);
    }

    #[Step(correlate: 'orderId')]
    public function onPaymentCharged(PaymentCharged $event): Completion
    {
        return new Completion(new ShipOrder($event->orderId));
    }
}
