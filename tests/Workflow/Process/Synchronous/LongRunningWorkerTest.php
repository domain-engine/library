<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Synchronous;

use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ChargePayment;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderConfirming;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPaying;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PaymentCharged;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\RequestBankTransfer;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\SendOrderConfirmation;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ShipOrder;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Tests\Workflow\Process\Store\InMemoryProcessStore;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use Fiber;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * One adapter serving request after request, as in a RoadRunner, FrankenPHP or Swoole worker. One InMemoryApplication
 * stands for the worker; a Fiber stands for a request that is suspended — aborted, or interleaved with another one as
 * coroutines are.
 */
final class LongRunningWorkerTest extends TestCase
{
    #[Test]
    public function aWorkerServesRequestsOneAfterAnother(): void
    {
        $store = new InMemoryProcessStore();
        $worker = new InMemoryApplication(
            [PrepaidOrderFulfilling::class => static fn (): PrepaidOrderFulfilling => new PrepaidOrderFulfilling()],
            $store,
        );

        $worker->happened(new OrderPlaced('order-1', 2));
        $worker->happened(new OrderPlaced('order-2', 1));
        $worker->happened(new BankTransferReceived('order-1'));

        self::assertEquals([
            new RequestBankTransfer('order-1'),
            new RequestBankTransfer('order-2'),
            new ReserveStock('order-1', 2),
        ], $worker->dispatched());
        self::assertNull($store->find(PrepaidOrderFulfilling::class, Correlation::of('orderId', 'order-1')));
        self::assertNotNull($store->find(PrepaidOrderFulfilling::class, Correlation::of('orderId', 'order-2')));
    }

    #[Test]
    public function aRequestThatFailedLeavesNothingBehindForTheNext(): void
    {
        $provider = new class () {
            public bool $failed = false;
        };
        $worker = self::fulfilment()
            ->handles(ChargePayment::class, static function (ChargePayment $command) use ($provider): array {
                if (!$provider->failed) {
                    $provider->failed = true;

                    throw new RuntimeException('Payment provider unavailable.');
                }

                return [new PaymentCharged($command->orderId)];
            });

        try {
            $worker->happened(new OrderPlaced('order-1', 2));
            self::fail('The first request was expected to fail.');
        } catch (RuntimeException) {
        }

        $worker->happened(new StockReserved('order-1'));
        $worker->happened(new OrderPlaced('order-2', 1));

        self::assertEquals([
            new ReserveStock('order-1', 2),
            new ChargePayment('order-1'),
            new ReserveStock('order-2', 1),
            new ChargePayment('order-2'),
            new ShipOrder('order-2'),
        ], $worker->dispatched(), 'the stray outcome of the failed request reaches no process');
    }

    #[Test]
    public function resetForgetsTheProcessesOfARequestThatWasAborted(): void
    {
        $worker = self::fulfilment(suspendingOnReserveStock: true);
        $aborted = new Fiber(static fn () => $worker->happened(new OrderPlaced('order-1', 2)));
        $aborted->start();

        $worker->reset();
        $worker->happened(new StockReserved('order-1'));

        self::assertTrue($aborted->isSuspended(), 'the aborted request never resumes');
        self::assertEquals(
            [new ReserveStock('order-1', 2)],
            $worker->dispatched(),
            'without reset(), the aborted request\'s process would still be in flight and continue',
        );
    }

    #[Test]
    public function resetForgetsACorrelatedProcessOfARequestThatWasAborted(): void
    {
        $worker = (new InMemoryApplication([OrderPaying::class => static fn (): OrderPaying => new OrderPaying()]))
            ->handles(ChargePayment::class, static function (): array {
                Fiber::suspend();

                return [];
            });
        $aborted = new Fiber(static fn () => $worker->happened(new OrderPlaced('order-1', 2)));
        $aborted->start();

        $worker->reset();
        $worker->happened(new PaymentCharged('order-1'));

        self::assertTrue($aborted->isSuspended(), 'the aborted request never resumes');
        self::assertEquals([new ChargePayment('order-1')], $worker->dispatched(), 'the payment finds no process in flight');
    }

    #[Test]
    public function concurrentRequestsRunOnAnAdapterEach(): void
    {
        $store = new InMemoryProcessStore();
        $first = self::fulfilment(suspendingOnReserveStock: true, store: $store);
        $second = self::fulfilment(suspendingOnReserveStock: true, store: $store);
        $firstRequest = new Fiber(static fn () => $first->happened(new OrderPlaced('order-1', 2)));
        $secondRequest = new Fiber(static fn () => $second->happened(new OrderPlaced('order-2', 1)));

        $firstRequest->start();
        $secondRequest->start();
        $firstRequest->resume();
        $secondRequest->resume();

        self::assertEquals(
            [new ReserveStock('order-1', 2), new ChargePayment('order-1'), new ShipOrder('order-1')],
            $first->dispatched(),
        );
        self::assertEquals(
            [new ReserveStock('order-2', 1), new ChargePayment('order-2'), new ShipOrder('order-2')],
            $second->dispatched(),
        );
    }

    #[Test]
    public function anAdapterSharedByConcurrentRequestsMixesUpTheirProcesses(): void
    {
        $worker = self::fulfilment(suspendingOnReserveStock: true);
        $firstRequest = new Fiber(static fn () => $worker->happened(new OrderPlaced('order-1', 2)));
        $secondRequest = new Fiber(static fn () => $worker->happened(new OrderPlaced('order-2', 1)));
        $firstRequest->start();
        $secondRequest->start();

        try {
            $firstRequest->resume();
            self::fail('The first request was expected to lose its process to the second.');
        } catch (ProcessContractViolation $lost) {
            self::assertStringContainsString('has not ended; last handled: onOrderPlaced(OrderPlaced)', $lost->getMessage());
        }

        self::assertContainsEquals(
            new ChargePayment('order-2'),
            $worker->dispatched(),
            'the stock reserved for order-1 continued the process of order-2',
        );
    }

    #[Test]
    public function aProcessObjectSharedAcrossRequestsIsRefused(): void
    {
        $shared = new OrderConfirming();
        $worker = new InMemoryApplication([OrderConfirming::class => static fn (): OrderConfirming => $shared]);
        $worker->happened(new OrderPlaced('order-1', 1));

        try {
            $worker->happened(new OrderPlaced('order-2', 1));
            self::fail('A process object reused for a second order was expected to be refused.');
        } catch (ProcessContractViolation $refused) {
            self::assertStringContainsString('has ended and cannot handle onOrderPlaced(OrderPlaced)', $refused->getMessage());
        }

        self::assertEquals([new SendOrderConfirmation('order-1')], $worker->dispatched());
    }

    /**
     * Stock is reserved and paid at once. With $suspendingOnReserveStock, the request is suspended while the stock is
     * being reserved, as a coroutine waiting for I/O is.
     */
    private static function fulfilment(
        bool $suspendingOnReserveStock = false,
        InMemoryProcessStore $store = new InMemoryProcessStore(),
    ): InMemoryApplication {
        return (new InMemoryApplication([OrderFulfilling::class => static fn (): OrderFulfilling => new OrderFulfilling()], $store))
            ->handles(ReserveStock::class, static function (ReserveStock $command) use ($suspendingOnReserveStock): array {
                if ($suspendingOnReserveStock) {
                    Fiber::suspend();
                }

                return [new StockReserved($command->orderId)];
            })
            ->handles(ChargePayment::class, static fn (ChargePayment $command): array => [new PaymentCharged($command->orderId)]);
    }
}
