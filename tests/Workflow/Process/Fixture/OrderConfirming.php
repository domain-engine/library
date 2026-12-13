<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Start;

/**
 * Policy: whenever an order is placed, confirm it to the customer.
 * It has no steps, so it completes after its start handler without returning a Completion.
 */
#[Process]
final class OrderConfirming
{
    #[Start]
    public function onOrderPlaced(OrderPlaced $event): SendOrderConfirmation
    {
        return new SendOrderConfirmation($event->orderId);
    }
}
