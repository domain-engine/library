<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process;

use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPaying;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PaymentCharged;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ShipOrder;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Correlation tells which process instance an event belongs to. The process keeps it stable
 * and refuses correlated events of other instances.
 */
final class ProcessManagerCorrelationTest extends TestCase
{
    #[Test]
    public function aCorrelatedStartCorrelatesTheProcessWithTheStartEvent(): void
    {
        $process = new OrderPaying();

        $process->handle(new OrderPlaced('order-1', 1));

        self::assertTrue($process->isCorrelatedWith(Correlation::of('orderId', 'order-1')));
        self::assertFalse($process->isCorrelatedWith(Correlation::of('orderId', 'order-2')));
    }

    #[Test]
    public function aCorrelatedStepContinuesTheProcessItBelongsTo(): void
    {
        $process = new OrderPaying();
        $process->handle(new OrderPlaced('order-1', 1));
        $process->releaseMessages();

        $process->handle(new PaymentCharged('order-1'));

        self::assertEquals([new ShipOrder('order-1')], $process->releaseMessages());
        self::assertTrue($process->hasEnded());
    }

    #[Test]
    public function aCorrelatedStepOfAnotherProcessInstanceIsRefused(): void
    {
        $process = new OrderPaying();
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('is correlated with orderId=order-1; onPaymentCharged(PaymentCharged) carrying orderId=order-2 does not belong to it');

        $process->handle(new PaymentCharged('order-2'));
    }

    #[Test]
    public function aProcessCanBeCorrelatedWithAValueLearnedWhileRunning(): void
    {
        $process = self::reservationAwaitingStock();
        $process->handle(new OrderPlaced('order-1', 1));
        $process->releaseMessages();

        $process->handle(new StockReserved('order-1'));

        self::assertEquals([new ShipOrder('order-1')], $process->releaseMessages());
        self::assertTrue($process->hasEnded());
    }

    #[Test]
    public function aCorrelatedStepRequiresTheProcessToBeCorrelated(): void
    {
        $process = new class () extends ProcessManager {
            #[Start]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'orderId')]
            protected function onStockReserved(StockReserved $event): void
            {
            }
        };
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('continues with onStockReserved(StockReserved) by "orderId", but it was never correlated by "orderId"');

        $process->handle(new StockReserved('order-1'));
    }

    #[Test]
    public function aCorrelatedStepCarryingNoValueBelongsToNoProcess(): void
    {
        $process = new PrepaidOrderFulfilling();
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('correlates onBankTransferReceived(BankTransferReceived) by "orderId", but the event carries no value there');

        $process->handle(new BankTransferReceived(null));
    }

    #[Test]
    public function aCorrelatedStartCarryingNoValueIsRefused(): void
    {
        $process = new class () extends ProcessManager {
            #[Start(correlate: 'orderId')]
            protected function onBankTransferReceived(BankTransferReceived $event): void
            {
            }
        };

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('but the event carries no value there, so it belongs to no process instance');

        $process->handle(new BankTransferReceived(null));
    }

    #[Test]
    public function aCorrelationKeepsItsValue(): void
    {
        $process = new class () extends ProcessManager {
            #[Start(correlate: 'orderId')]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
                $this->correlate('orderId', 'another-order');
            }
        };

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('is correlated with orderId=order-1 and cannot be re-correlated with orderId=another-order');

        $process->handle(new OrderPlaced('order-1', 1));
    }

    private static function reservationAwaitingStock(): ProcessManager
    {
        return new class () extends ProcessManager {
            #[Start]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
                $this->correlate('orderId', $event->orderId);
                $this->send(new ReserveStock($event->orderId, $event->quantity));
            }

            #[Step(correlate: 'orderId')]
            protected function onStockReserved(StockReserved $event): void
            {
                $this->send(new ShipOrder($event->orderId));
                $this->end();
            }
        };
    }
}
