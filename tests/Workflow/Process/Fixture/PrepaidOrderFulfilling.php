<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;

/**
 * Persistent process: a prepaid order waits for the bank transfer, possibly for days, then reserves
 * its stock. The quantity is not on the transfer, so continuing proves the state was restored.
 */
#[Persistent]
final class PrepaidOrderFulfilling extends ProcessManager
{
    private string $orderId = '';

    private int $quantity = 0;

    #[Start(correlate: 'orderId')]
    protected function onOrderPlaced(OrderPlaced $event): void
    {
        $this->orderId = $event->orderId;
        $this->quantity = $event->quantity;
        $this->send(new RequestBankTransfer($event->orderId));
    }

    #[Step(correlate: 'orderId')]
    protected function onBankTransferReceived(BankTransferReceived $event): void
    {
        $this->send(new ReserveStock($this->orderId, $this->quantity));
        $this->end();
    }
}
