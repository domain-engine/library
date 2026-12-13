<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;

/**
 * Persistent process with both kinds of steps, waiting twice. Within the request that placed the order, it learns the
 * transfer number from the outcome of its own command and keeps it in $transferId, the property its booking step
 * correlates by. In a later request the bank books the transfer under that number, and the order is confirmed; in
 * another, the money is received for the order, and the stock is reserved and the order shipped within that request.
 */
#[Process]
#[Persistent]
final class PrepaidOrderShipping
{
    private string $orderId = '';

    private int $quantity = 0;

    private ?string $transferId = null; // @phpstan-ignore property.onlyWritten (read as its correlation, by name)

    #[Start(correlate: 'orderId')]
    public function onOrderPlaced(OrderPlaced $event): RequestBankTransfer
    {
        $this->orderId = $event->orderId;
        $this->quantity = $event->quantity;

        return new RequestBankTransfer($event->orderId);
    }

    #[Step]
    public function onBankTransferRequested(BankTransferRequested $event): void
    {
        $this->transferId = $event->transferId;
    }

    #[Step(correlate: 'transferId')]
    public function onBankTransferBooked(BankTransferBooked $event): SendOrderConfirmation
    {
        return new SendOrderConfirmation($this->orderId);
    }

    #[Step(correlate: 'orderId')]
    public function onBankTransferReceived(BankTransferReceived $event): ReserveStock
    {
        return new ReserveStock($this->orderId, $this->quantity);
    }

    #[Step]
    public function onStockReserved(StockReserved $event): Completion
    {
        return new Completion(new ShipOrder($this->orderId));
    }
}
