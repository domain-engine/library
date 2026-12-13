<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process;

use DomainEngine\Library\Tests\Workflow\Process\Fixture\CancelOrder;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ChargePayment;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderConfirming;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderRejected;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PaymentCharged;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\SendOrderConfirmation;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ShipOrder;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockUnavailable;
use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use DomainEngine\Library\Workflow\Process\ProcessInstance;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * How a process manager behaves — and how an application unit-tests its own process managers: call a handler and
 * assert what it returns, or handle events through a ProcessInstance and assert the released messages and whether
 * the process has completed.
 */
final class ProcessInstanceTest extends TestCase
{
    #[Test]
    public function aPolicyIsTestedByWhatItsHandlerReturns(): void
    {
        $process = new OrderConfirming();

        self::assertEquals(new SendOrderConfirmation('order-1'), $process->onOrderPlaced(new OrderPlaced('order-1', 1)));
    }

    #[Test]
    public function aHandlerIsTestedByWhatItReturns(): void
    {
        $process = new OrderFulfilling();

        self::assertEquals(new ReserveStock('order-1', 2), $process->onOrderPlaced(new OrderPlaced('order-1', 2)));
        self::assertEquals(new Completion(new ShipOrder('order-1')), $process->onPaymentCharged(new PaymentCharged('order-1')));
    }

    #[Test]
    public function theStartEventRecordsTheFirstDecisions(): void
    {
        $process = ProcessInstance::of(new OrderFulfilling());

        $process->handle(new OrderPlaced('order-1', 2));

        self::assertEquals([new ReserveStock('order-1', 2)], $process->releaseMessages());
        self::assertFalse($process->hasCompleted());
    }

    #[Test]
    public function stepsContinueTheProcessUntilItCompletes(): void
    {
        $process = ProcessInstance::of(new OrderFulfilling());
        $process->handle(new OrderPlaced('order-1', 2));
        $process->releaseMessages();

        $process->handle(new StockReserved('order-1'));
        self::assertEquals([new ChargePayment('order-1')], $process->releaseMessages());
        self::assertFalse($process->hasCompleted());

        $process->handle(new PaymentCharged('order-1'));
        self::assertEquals([new ShipOrder('order-1')], $process->releaseMessages());
        self::assertTrue($process->hasCompleted());
    }

    #[Test]
    public function messagesOfTheCompletionAreKeptInTheirOrder(): void
    {
        $process = ProcessInstance::of(new OrderFulfilling());
        $process->handle(new OrderPlaced('order-1', 2));
        $process->releaseMessages();

        $process->handle(new StockUnavailable('order-1'));

        self::assertEquals(
            [new CancelOrder('order-1'), new OrderRejected('order-1')],
            $process->releaseMessages(),
        );
        self::assertTrue($process->hasCompleted());
    }

    #[Test]
    public function aProcessMayCompleteInItsStartHandler(): void
    {
        $process = ProcessInstance::of(new OrderFulfilling());

        $process->handle(new OrderPlaced('order-1', 0));

        self::assertSame([], $process->releaseMessages());
        self::assertTrue($process->hasCompleted());
    }

    #[Test]
    public function aProcessWithoutStepsCompletesAfterItsStartHandler(): void
    {
        $process = ProcessInstance::of(new OrderConfirming());

        $process->handle(new OrderPlaced('order-1', 1));

        self::assertEquals([new SendOrderConfirmation('order-1')], $process->releaseMessages());
        self::assertTrue($process->hasCompleted());
    }

    #[Test]
    public function aGeneratorHandlerDecidesTheMessagesItYieldsInOrder(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            /** @return iterable<SendOrderConfirmation|ChargePayment|ReserveStock> */
            #[Start]
            public function onOrderPlaced(OrderPlaced $event): iterable
            {
                yield new SendOrderConfirmation($event->orderId);

                if ($event->quantity > 10) {
                    yield new ChargePayment($event->orderId); // a large order is paid before its stock is reserved
                }

                yield new ReserveStock($event->orderId, $event->quantity);
            }

            #[Step]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion();
            }
        });

        $process->handle(new OrderPlaced('order-1', 12));

        self::assertEquals(
            [new SendOrderConfirmation('order-1'), new ChargePayment('order-1'), new ReserveStock('order-1', 12)],
            $process->releaseMessages(),
        );
        self::assertFalse($process->hasCompleted());
    }

    #[Test]
    public function aHandlerMayDecideNothing(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            #[Start]
            public function onOrderPlaced(OrderPlaced $event): ?ReserveStock
            {
                if ($event->quantity < 1) {
                    return new ReserveStock($event->orderId, $event->quantity);
                }

                return null;
            }

            #[Step]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion();
            }
        });

        $process->handle(new OrderPlaced('order-1', 1));

        self::assertSame([], $process->releaseMessages());
        self::assertFalse($process->hasCompleted());
    }

    #[Test]
    public function releasedMessagesAreHandedOverOnlyOnce(): void
    {
        $process = ProcessInstance::of(new OrderFulfilling());
        $process->handle(new OrderPlaced('order-1', 2));

        $process->releaseMessages();

        self::assertSame([], $process->releaseMessages());
    }

    #[Test]
    public function aFailingHandlerDiscardsAllItsDecisions(): void
    {
        $process = $this->processThatFailedAfterDeciding();

        self::assertSame([], $process->releaseMessages());
        self::assertFalse($process->isCorrelatedWith(Correlation::of('orderId', 'order-1')));
        self::assertFalse($process->hasCompleted());
    }

    #[Test]
    public function aFailedProcessRefusesFurtherEvents(): void
    {
        $process = $this->processThatFailedAfterDeciding();

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('failed in onOrderPlaced(OrderPlaced) and cannot handle onStockReserved(StockReserved). Discard this instance.');

        $process->handle(new StockReserved('order-1'));
    }

    #[Test]
    public function aFailedProcessExplainsThatItFailedInsteadOfCompleting(): void
    {
        $process = $this->processThatFailedAfterDeciding();

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has not completed because it failed in onOrderPlaced(OrderPlaced)');

        $process->assertCompleted();
    }

    #[Test]
    public function aCompletedProcessStaysIdentifiedByItsCorrelation(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            #[Start(correlate: 'orderId')]
            public function onOrderPlaced(OrderPlaced $event): void
            {
            }
        });

        $process->handle(new OrderPlaced('order-1', 1));

        self::assertTrue($process->hasCompleted());
        self::assertTrue($process->isCorrelatedWith(Correlation::of('orderId', 'order-1')));
        self::assertFalse($process->isCorrelatedWith(Correlation::of('orderId', 'order-2')));
    }

    #[Test]
    public function handlersMayShareTheNamesOfTheInstancesOwnMethods(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            #[Start]
            public function handle(OrderPlaced $event): ReserveStock
            {
                return new ReserveStock($event->orderId, $event->quantity);
            }

            #[Step]
            public function snapshot(StockReserved $event): Completion
            {
                return new Completion(new ChargePayment($event->orderId));
            }
        });

        $process->handle(new OrderPlaced('order-1', 2));
        $process->handle(new StockReserved('order-1'));

        self::assertEquals(
            [new ReserveStock('order-1', 2), new ChargePayment('order-1')],
            $process->releaseMessages(),
        );
        self::assertTrue($process->hasCompleted());
    }

    #[Test]
    public function aCompletedProcessPassesTheCompletionAssertion(): void
    {
        $process = ProcessInstance::of(new OrderFulfilling());
        $process->handle(new OrderPlaced('order-1', 0));

        $process->assertCompleted();

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aProcessThatHasNotCompletedExplainsItsProgress(): void
    {
        $process = ProcessInstance::of(new OrderFulfilling());
        $process->handle(new OrderPlaced('order-1', 2));
        $process->handle(new StockReserved('order-1'));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage(
            'Process ' . OrderFulfilling::class . " has not completed; last handled: onStockReserved(StockReserved).\n"
            . 'Steps it can still take: onStockReserved(StockReserved), onStockUnavailable(StockUnavailable), '
            . "onPaymentCharged(PaymentCharged).\n",
        );

        $process->assertCompleted();
    }

    /**
     * A process whose start handler is correlated and yields a command — and then throws.
     */
    private function processThatFailedAfterDeciding(): ProcessInstance
    {
        $process = ProcessInstance::of(new #[Process] class () {
            /** @return iterable<ReserveStock> */
            #[Start(correlate: 'orderId')]
            public function onOrderPlaced(OrderPlaced $event): iterable
            {
                yield new ReserveStock($event->orderId, $event->quantity);

                throw new RuntimeException('Stock service unavailable.');
            }

            #[Step]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion();
            }
        });

        try {
            $process->handle(new OrderPlaced('order-1', 1));
        } catch (RuntimeException $failure) {
            self::assertSame('Stock service unavailable.', $failure->getMessage());

            return $process;
        }

        self::fail('The failure of the handler was expected to propagate.');
    }
}
