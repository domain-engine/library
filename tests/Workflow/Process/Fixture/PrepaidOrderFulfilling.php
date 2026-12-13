<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;

/**
 * Persistent process: a prepaid order waits for the bank transfer, possibly for days, then reserves
 * its stock. The quantity is not on the transfer, so continuing proves the state was restored.
 */
#[Process]
#[Persistent]
final class PrepaidOrderFulfilling
{
    private string $orderId = '';

    private int $quantity = 0;

    #[Start(correlate: 'orderId')]
    public function onOrderPlaced(OrderPlaced $event): RequestBankTransfer
    {
        $this->orderId = $event->orderId;
        $this->quantity = $event->quantity;

        return new RequestBankTransfer($event->orderId);
    }

    #[Step(correlate: 'orderId')]
    public function onBankTransferReceived(BankTransferReceived $event): Completion
    {
        return new Completion(new ReserveStock($this->orderId, $this->quantity));
    }
}
