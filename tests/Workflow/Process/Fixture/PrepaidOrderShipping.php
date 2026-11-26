<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;

/**
 * Persistent process with both kinds of steps, waiting twice. Within the request that placed the order, it learns the
 * transfer number from the outcome of its own command. In a later request the bank books the transfer under that
 * number, and the order is confirmed; in another, the money is received for the order, and the stock is reserved and
 * the order shipped within that request.
 */
#[Persistent]
final class PrepaidOrderShipping extends ProcessManager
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

    #[Step]
    protected function onBankTransferRequested(BankTransferRequested $event): void
    {
        $this->correlate('transferId', $event->transferId);
    }

    #[Step(correlate: 'transferId')]
    protected function onBankTransferBooked(BankTransferBooked $event): void
    {
        $this->send(new SendOrderConfirmation($this->orderId));
    }

    #[Step(correlate: 'orderId')]
    protected function onBankTransferReceived(BankTransferReceived $event): void
    {
        $this->send(new ReserveStock($this->orderId, $this->quantity));
    }

    #[Step]
    protected function onStockReserved(StockReserved $event): void
    {
        $this->send(new ShipOrder($this->orderId));
        $this->end();
    }
}
