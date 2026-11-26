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
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * How a process manager behaves — and how an application unit-tests its own process managers:
 * handle an event, assert the released messages and whether the process has ended.
 */
final class ProcessManagerTest extends TestCase
{
    #[Test]
    public function theStartEventRecordsTheFirstDecisions(): void
    {
        $process = new OrderFulfilling();

        $process->handle(new OrderPlaced('order-1', 2));

        self::assertEquals([new ReserveStock('order-1', 2)], $process->releaseMessages());
        self::assertFalse($process->hasEnded());
    }

    #[Test]
    public function stepsContinueTheProcessUntilItEnds(): void
    {
        $process = new OrderFulfilling();
        $process->handle(new OrderPlaced('order-1', 2));
        $process->releaseMessages();

        $process->handle(new StockReserved('order-1'));
        self::assertEquals([new ChargePayment('order-1')], $process->releaseMessages());
        self::assertFalse($process->hasEnded());

        $process->handle(new PaymentCharged('order-1'));
        self::assertEquals([new ShipOrder('order-1')], $process->releaseMessages());
        self::assertTrue($process->hasEnded());
    }

    #[Test]
    public function decisionsOfTheEndingHandlerAreKeptInTheOrderTheyWereMade(): void
    {
        $process = new OrderFulfilling();
        $process->handle(new OrderPlaced('order-1', 2));
        $process->releaseMessages();

        $process->handle(new StockUnavailable('order-1'));

        self::assertEquals(
            [new CancelOrder('order-1'), new OrderRejected('order-1')],
            $process->releaseMessages(),
        );
        self::assertTrue($process->hasEnded());
    }

    #[Test]
    public function aProcessMayEndInItsStartHandler(): void
    {
        $process = new OrderFulfilling();

        $process->handle(new OrderPlaced('order-1', 0));

        self::assertSame([], $process->releaseMessages());
        self::assertTrue($process->hasEnded());
    }

    #[Test]
    public function aProcessWithoutStepsEndsAfterItsStartHandler(): void
    {
        $process = new OrderConfirming();

        $process->handle(new OrderPlaced('order-1', 1));

        self::assertEquals([new SendOrderConfirmation('order-1')], $process->releaseMessages());
        self::assertTrue($process->hasEnded());
    }

    #[Test]
    public function releasedMessagesAreHandedOverOnlyOnce(): void
    {
        $process = new OrderFulfilling();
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
        self::assertFalse($process->hasEnded());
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
    public function aFailedProcessExplainsThatItFailedInsteadOfEnding(): void
    {
        $process = $this->processThatFailedAfterDeciding();

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has not ended because it failed in onOrderPlaced(OrderPlaced)');

        $process->assertEnded();
    }

    #[Test]
    public function anEndedProcessStaysIdentifiedByItsCorrelation(): void
    {
        $process = new class () extends ProcessManager {
            #[Start(correlate: 'orderId')]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
            }
        };

        $process->handle(new OrderPlaced('order-1', 1));

        self::assertTrue($process->hasEnded());
        self::assertTrue($process->isCorrelatedWith(Correlation::of('orderId', 'order-1')));
        self::assertFalse($process->isCorrelatedWith(Correlation::of('orderId', 'order-2')));
    }

    #[Test]
    public function handlersMayShareTheNamesOfTheProcessManagersOwnPrivateMethods(): void
    {
        $process = new class () extends ProcessManager {
            #[Start]
            protected function start(OrderPlaced $event): void
            {
                $this->send(new ReserveStock($event->orderId, $event->quantity));
            }

            #[Step]
            protected function definition(StockReserved $event): void
            {
                $this->send(new ChargePayment($event->orderId));
                $this->end();
            }
        };

        $process->handle(new OrderPlaced('order-1', 2));
        $process->handle(new StockReserved('order-1'));

        self::assertEquals(
            [new ReserveStock('order-1', 2), new ChargePayment('order-1')],
            $process->releaseMessages(),
        );
        self::assertTrue($process->hasEnded());
    }

    #[Test]
    public function anEndedProcessPassesTheEndAssertion(): void
    {
        $process = new OrderFulfilling();
        $process->handle(new OrderPlaced('order-1', 0));

        $process->assertEnded();

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aProcessThatHasNotEndedExplainsItsProgress(): void
    {
        $process = new OrderFulfilling();
        $process->handle(new OrderPlaced('order-1', 2));
        $process->handle(new StockReserved('order-1'));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage(
            'Process ' . OrderFulfilling::class . " has not ended; last handled: onStockReserved(StockReserved).\n"
            . 'Steps it can still take: onStockReserved(StockReserved), onStockUnavailable(StockUnavailable), '
            . "onPaymentCharged(PaymentCharged).\n",
        );

        $process->assertEnded();
    }

    /**
     * A process whose start handler sends, correlates and ends — and then throws.
     */
    private function processThatFailedAfterDeciding(): ProcessManager
    {
        $process = new class () extends ProcessManager {
            #[Start]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
                $this->send(new ReserveStock($event->orderId, $event->quantity));
                $this->correlate('orderId', $event->orderId);
                $this->end();

                throw new RuntimeException('Stock service unavailable.');
            }

            #[Step]
            protected function onStockReserved(StockReserved $event): void
            {
            }
        };

        try {
            $process->handle(new OrderPlaced('order-1', 1));
        } catch (RuntimeException $failure) {
            self::assertSame('Stock service unavailable.', $failure->getMessage());

            return $process;
        }

        self::fail('The failure of the handler was expected to propagate.');
    }
}
