<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;

/**
 * Policy: whenever an order is placed, confirm it to the customer.
 * It has no steps, so it ends after its start handler without calling end().
 */
final class OrderConfirming extends ProcessManager
{
    #[Start]
    protected function onOrderPlaced(OrderPlaced $event): void
    {
        $this->send(new SendOrderConfirmation($event->orderId));
    }
}
