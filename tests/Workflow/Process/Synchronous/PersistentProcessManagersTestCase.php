<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Synchronous;

use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferBooked;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferRequested;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderConfirming;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderShipping;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\RequestBankTransfer;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\SendOrderConfirmation;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ShipOrder;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\ProcessAlreadyStored;
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Process\ProcessSnapshot;
use DomainEngine\Library\Workflow\Process\ProcessStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A persistent process waits in the store between requests and continues when its event happens — also when its
 * messages travel asynchronously: delivered again, out of order, or failing on the way. Each InMemoryApplication
 * stands for one request; the store is shared between them.
 */
abstract class PersistentProcessManagersTestCase extends TestCase
{
    private ProcessStore $store;

    abstract protected function newStore(): ProcessStore;

    protected function setUp(): void
    {
        $this->store = $this->newStore();
    }

    #[Test]
    public function aProcessThatHasNotEndedWaitsInTheStore(): void
    {
        $request = $this->request();

        $request->happened(new OrderPlaced('order-1', 2));

        self::assertEquals([new RequestBankTransfer('order-1')], $request->dispatched());
        self::assertEquals(
            new ProcessSnapshot(PrepaidOrderFulfilling::class, [self::order('order-1')], ['orderId' => 'order-1', 'quantity' => 2]),
            $this->stored(PrepaidOrderFulfilling::class, self::order('order-1')),
        );
    }

    #[Test]
    public function anEventOfALaterRequestContinuesTheStoredProcessUntilItEnds(): void
    {
        $this->request()->happened(new OrderPlaced('order-1', 2));
        $laterRequest = $this->request();

        $laterRequest->happened(new BankTransferReceived('order-1'));

        self::assertEquals([new ReserveStock('order-1', 2)], $laterRequest->dispatched());
        self::assertNull($this->stored(PrepaidOrderFulfilling::class, self::order('order-1')));
    }

    #[Test]
    public function aProcessThatEndsWithinItsStartIsNeverStored(): void
    {
        $request = $this->request()
            ->handles(RequestBankTransfer::class, static fn (RequestBankTransfer $command): array => [new BankTransferReceived($command->orderId)]);

        $request->happened(new OrderPlaced('order-1', 2));

        self::assertEquals([new RequestBankTransfer('order-1'), new ReserveStock('order-1', 2)], $request->dispatched());
        self::assertNull($this->stored(PrepaidOrderFulfilling::class, self::order('order-1')));
    }

    #[Test]
    public function aProcessWaitingTwiceIsFoundByAnyOfItsCorrelationsIncludingOneItLearned(): void
    {
        $placing = $this->shipping()
            ->handles(RequestBankTransfer::class, static fn (RequestBankTransfer $command): array => [new BankTransferRequested($command->orderId, 'transfer-7')]);
        $placing->happened(new OrderPlaced('order-1', 2));
        $waiting = $this->stored(PrepaidOrderShipping::class, self::transfer('transfer-7'));

        $booking = $this->shipping();
        $booking->happened(new BankTransferBooked('transfer-7'));
        $stillWaiting = $this->stored(PrepaidOrderShipping::class, self::order('order-1'));

        $receiving = $this->shipping()
            ->handles(ReserveStock::class, static fn (ReserveStock $command): array => [new StockReserved($command->orderId)]);
        $receiving->happened(new BankTransferReceived('order-1'));

        self::assertEquals([new RequestBankTransfer('order-1')], $placing->dispatched());
        self::assertEquals([self::order('order-1'), self::transfer('transfer-7')], $waiting?->correlations);
        self::assertEquals([new SendOrderConfirmation('order-1')], $booking->dispatched());
        self::assertEquals($waiting, $stillWaiting, 'continued and stored again, with its state and correlations');
        self::assertEquals([new ReserveStock('order-1', 2), new ShipOrder('order-1')], $receiving->dispatched());
        self::assertNull($this->stored(PrepaidOrderShipping::class, self::order('order-1')));
        self::assertNull($this->stored(PrepaidOrderShipping::class, self::transfer('transfer-7')));
    }

    #[Test]
    public function onlyThePersistentOfTheProcessesAnEventStartsWaits(): void
    {
        $request = new InMemoryApplication([
            OrderConfirming::class => static fn (): OrderConfirming => new OrderConfirming(),
            PrepaidOrderFulfilling::class => static fn (): PrepaidOrderFulfilling => new PrepaidOrderFulfilling(),
        ], $this->store);

        $request->happened(new OrderPlaced('order-1', 2));

        self::assertEquals([new SendOrderConfirmation('order-1'), new RequestBankTransfer('order-1')], $request->dispatched());
        self::assertNotNull($this->stored(PrepaidOrderFulfilling::class, self::order('order-1')));
    }

    #[Test]
    public function aSecondStartForTheSameOrderDoesNotReplaceTheWaitingProcess(): void
    {
        $this->request()->happened(new OrderPlaced('order-1', 2));

        try {
            $this->request()->happened(new OrderPlaced('order-1', 5));
            self::fail('The second start was expected to be refused.');
        } catch (ProcessAlreadyStored $refused) {
            self::assertStringContainsString('correlated with orderId=order-1 is already stored', $refused->getMessage());
        }

        self::assertSame(2, $this->stored(PrepaidOrderFulfilling::class, self::order('order-1'))?->state['quantity']);
    }

    #[Test]
    public function aStartDeliveredAgainAfterItsProcessEndedStartsANewProcess(): void
    {
        $this->request()->happened(new OrderPlaced('order-1', 2));
        $this->request()->happened(new BankTransferReceived('order-1'));
        $redelivery = $this->request();

        $redelivery->happened(new OrderPlaced('order-1', 2));

        self::assertEquals([new RequestBankTransfer('order-1')], $redelivery->dispatched(), 'only an inbox of the transport can tell it apart');
        self::assertNotNull($this->stored(PrepaidOrderFulfilling::class, self::order('order-1')));
    }

    #[Test]
    public function aStepDeliveredAgainAfterItsProcessEndedIsIgnored(): void
    {
        $this->request()->happened(new OrderPlaced('order-1', 2));
        $this->request()->happened(new BankTransferReceived('order-1'));
        $redelivery = $this->request();

        $redelivery->happened(new BankTransferReceived('order-1'));

        self::assertSame([], $redelivery->dispatched());
    }

    #[Test]
    public function aStepThatArrivesBeforeItsStartIsLost(): void
    {
        $early = $this->request();
        $early->happened(new BankTransferReceived('order-1'));
        $placing = $this->request();

        $placing->happened(new OrderPlaced('order-1', 2));

        self::assertSame([], $early->dispatched());
        self::assertEquals([new RequestBankTransfer('order-1')], $placing->dispatched());
        self::assertNotNull($this->stored(PrepaidOrderFulfilling::class, self::order('order-1')), 'it now waits for an event that has already happened');
    }

    #[Test]
    public function aCausalStepCannotReachAStoredProcessFromALaterRequest(): void
    {
        $this->shipping()
            ->handles(RequestBankTransfer::class, static fn (RequestBankTransfer $command): array => [new BankTransferRequested($command->orderId, 'transfer-7')])
            ->happened(new OrderPlaced('order-1', 2));
        $laterRequest = $this->shipping();

        $laterRequest->happened(new StockReserved('order-1'));

        self::assertSame([], $laterRequest->dispatched(), 'an outcome arriving asynchronously needs #[Step(correlate: ...)]');
        self::assertNotNull($this->stored(PrepaidOrderShipping::class, self::order('order-1')));
    }

    #[Test]
    public function aFailedStepLeavesTheStoredProcessAsItWasForTheRedelivery(): void
    {
        $this->request()->happened(new OrderPlaced('order-1', 2));
        $failing = $this->request()
            ->handles(ReserveStock::class, static fn (): never => throw new RuntimeException('Stock service unavailable.'));

        try {
            $failing->happened(new BankTransferReceived('order-1'));
            self::fail('The failure was expected to reach whoever delivered the event.');
        } catch (RuntimeException $failure) {
            self::assertSame('Stock service unavailable.', $failure->getMessage());
        }

        $waiting = $this->stored(PrepaidOrderFulfilling::class, self::order('order-1'));
        $redelivery = $this->request();
        $redelivery->happened(new BankTransferReceived('order-1'));

        self::assertSame(['orderId' => 'order-1', 'quantity' => 2], $waiting?->state);
        self::assertEquals([new ReserveStock('order-1', 2)], $redelivery->dispatched());
        self::assertNull($this->stored(PrepaidOrderFulfilling::class, self::order('order-1')));
    }

    #[Test]
    public function aStoredProcessThatEndsIsNotRestoredAgainByALaterEventOfTheSameRequest(): void
    {
        $this->request()->happened(new OrderPlaced('order-1', 2));
        $bank = new class () {
            public bool $notifiedTwice = false;
        };
        $laterRequest = $this->request()
            ->handles(ReserveStock::class, static function (ReserveStock $command) use ($bank): array {
                if ($bank->notifiedTwice) {
                    return [];
                }

                $bank->notifiedTwice = true;

                return [new BankTransferReceived($command->orderId)];
            });

        $laterRequest->happened(new BankTransferReceived('order-1'));

        self::assertEquals([new ReserveStock('order-1', 2)], $laterRequest->dispatched());
        self::assertNull($this->stored(PrepaidOrderFulfilling::class, self::order('order-1')));
    }

    #[Test]
    public function anEventOfNoStoredProcessIsIgnored(): void
    {
        $this->request()->happened(new OrderPlaced('order-1', 2));
        $laterRequest = $this->request();

        $laterRequest->happened(new BankTransferReceived('order-2'));
        $laterRequest->happened(new BankTransferReceived(null));

        self::assertSame([], $laterRequest->dispatched());
        self::assertNotNull($this->stored(PrepaidOrderFulfilling::class, self::order('order-1')));
    }

    /**
     * @param class-string<ProcessManager> $process
     */
    private function stored(string $process, Correlation $correlation): ?ProcessSnapshot
    {
        return $this->store->find($process, $correlation);
    }

    private function request(): InMemoryApplication
    {
        return new InMemoryApplication(
            [PrepaidOrderFulfilling::class => static fn (): PrepaidOrderFulfilling => new PrepaidOrderFulfilling()],
            $this->store,
        );
    }

    private function shipping(): InMemoryApplication
    {
        return new InMemoryApplication(
            [PrepaidOrderShipping::class => static fn (): PrepaidOrderShipping => new PrepaidOrderShipping()],
            $this->store,
        );
    }

    private static function order(string $orderId): Correlation
    {
        return Correlation::of('orderId', $orderId);
    }

    private static function transfer(string $transferId): Correlation
    {
        return Correlation::of('transferId', $transferId);
    }
}
