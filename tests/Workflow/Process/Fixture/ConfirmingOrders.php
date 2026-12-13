<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Start;

/**
 * A parent class declaring a handler, to show how subclasses may override it.
 */
abstract class ConfirmingOrders
{
    #[Start]
    public function onOrderPlaced(OrderPlaced $event): SendOrderConfirmation
    {
        return new SendOrderConfirmation($event->orderId);
    }
}
