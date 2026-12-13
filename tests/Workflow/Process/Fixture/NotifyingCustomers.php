<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Start;

/**
 * An abstract class marked #[Process]: it cannot be one process instance, only a concrete class can.
 */
#[Process]
abstract class NotifyingCustomers
{
    #[Start]
    public function onOrderPlaced(OrderPlaced $event): SendOrderConfirmation
    {
        return new SendOrderConfirmation($event->orderId);
    }
}
