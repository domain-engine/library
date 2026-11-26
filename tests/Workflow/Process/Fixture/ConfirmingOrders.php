<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;

/**
 * A parent class declaring a handler, to show how subclasses may override it.
 */
abstract class ConfirmingOrders extends ProcessManager
{
    #[Start]
    protected function onOrderPlaced(OrderPlaced $event): void
    {
        $this->send(new SendOrderConfirmation($event->orderId));
    }
}
