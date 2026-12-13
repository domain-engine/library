<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process;

use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferBooked;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferRequested;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPaying;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PaymentCharged;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderShipping;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\SendOrderConfirmation;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ShipOrder;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use DomainEngine\Library\Workflow\Process\ProcessInstance;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Correlation tells which process instance an event belongs to. The instance keeps it stable
 * and refuses correlated events of other instances.
 */
final class ProcessInstanceCorrelationTest extends TestCase
{
    #[Test]
    public function aCorrelatedStartCorrelatesTheProcessWithTheStartEvent(): void
    {
        $process = ProcessInstance::of(new OrderPaying());

        $process->handle(new OrderPlaced('order-1', 1));

        self::assertTrue($process->isCorrelatedWith(Correlation::of('orderId', 'order-1')));
        self::assertFalse($process->isCorrelatedWith(Correlation::of('orderId', 'order-2')));
    }

    #[Test]
    public function aCorrelatedStepContinuesTheProcessItBelongsTo(): void
    {
        $process = ProcessInstance::of(new OrderPaying());
        $process->handle(new OrderPlaced('order-1', 1));
        $process->releaseMessages();

        $process->handle(new PaymentCharged('order-1'));

        self::assertEquals([new ShipOrder('order-1')], $process->releaseMessages());
        self::assertTrue($process->hasCompleted());
    }

    #[Test]
    public function aCorrelatedStepOfAnotherProcessInstanceIsRefused(): void
    {
        $process = ProcessInstance::of(new OrderPaying());
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('is correlated with orderId=order-1; onPaymentCharged(PaymentCharged) carrying orderId=order-2 does not belong to it');

        $process->handle(new PaymentCharged('order-2'));
    }

    #[Test]
    public function aProcessIsCorrelatedByItsPropertyNamedLikeTheCorrelation(): void
    {
        $process = ProcessInstance::of(new PrepaidOrderShipping());
        $process->handle(new OrderPlaced('order-1', 1));
        self::assertFalse($process->isCorrelatedWith(Correlation::of('transferId', 'transfer-1')), 'its $transferId is still null');

        $process->handle(new BankTransferRequested('order-1', 'transfer-1'));
        $process->releaseMessages();
        $process->handle(new BankTransferBooked('transfer-1'));

        self::assertTrue($process->isCorrelatedWith(Correlation::of('transferId', 'transfer-1')));
        self::assertEquals([new SendOrderConfirmation('order-1')], $process->releaseMessages());
    }

    #[Test]
    public function aProcessCanBeCorrelatedWithAValueLearnedWhileRunning(): void
    {
        $process = self::reservationAwaitingStock();
        $process->handle(new OrderPlaced('order-1', 1));
        $process->releaseMessages();

        $process->handle(new StockReserved('order-1'));

        self::assertEquals([new ShipOrder('order-1')], $process->releaseMessages());
        self::assertTrue($process->hasCompleted());
    }

    #[Test]
    public function aCorrelatedStepRequiresTheProcessToBeCorrelated(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            #[Start]
            public function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'orderId')]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion();
            }
        });
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('continues with onStockReserved(StockReserved) by "orderId", but it was never correlated by "orderId". '
            . 'Correlate it on start (#[Start(correlate: ...)]) or keep the value in its property $orderId.');

        $process->handle(new StockReserved('order-1'));
    }

    #[Test]
    public function aCorrelatedStepCarryingNoValueBelongsToNoProcess(): void
    {
        $process = ProcessInstance::of(new PrepaidOrderFulfilling());
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('correlates onBankTransferReceived(BankTransferReceived) by "orderId", but the event carries no value there');

        $process->handle(new BankTransferReceived(null));
    }

    #[Test]
    public function aCorrelatedStartCarryingNoValueIsRefused(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            #[Start(correlate: 'orderId')]
            public function onBankTransferReceived(BankTransferReceived $event): void
            {
            }
        });

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('but the event carries no value there, so it belongs to no process instance');

        $process->handle(new BankTransferReceived(null));
    }

    #[Test]
    public function aCorrelationKeepsItsValue(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            private string $orderId = ''; // @phpstan-ignore property.onlyWritten (read as the process's correlation)

            #[Start(correlate: 'orderId')]
            public function onOrderPlaced(OrderPlaced $event): void
            {
                $this->orderId = 'another-order';
            }
        });

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('is correlated with orderId=order-1 and cannot be re-correlated with orderId=another-order');

        $process->handle(new OrderPlaced('order-1', 1));
    }

    #[Test]
    public function aCorrelationStaysWhenItsPropertyIsCleared(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            private ?string $orderId = null; // @phpstan-ignore property.onlyWritten (read as the process's correlation)

            #[Start]
            public function onOrderPlaced(OrderPlaced $event): void
            {
                $this->orderId = $event->orderId;
            }

            #[Step(correlate: 'orderId')]
            public function onPaymentCharged(PaymentCharged $event): void
            {
                $this->orderId = null;
            }

            #[Step(correlate: 'orderId')]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion();
            }
        });
        $process->handle(new OrderPlaced('order-1', 1));

        $process->handle(new PaymentCharged('order-1'));

        self::assertTrue($process->isCorrelatedWith(Correlation::of('orderId', 'order-1')));
    }

    #[Test]
    public function aPropertyNotSetYetHoldsNoCorrelation(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            private string $orderId; // @phpstan-ignore property.unused (only its absence of a value matters)

            #[Start]
            public function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'orderId')]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion();
            }
        });

        $process->handle(new OrderPlaced('order-1', 1));

        self::assertFalse($process->isCorrelatedWith(Correlation::of('orderId', 'order-1')));
    }

    #[Test]
    public function aFailingHandlerLeavesNoCorrelationOfItsProperty(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            private ?string $orderId = null; // @phpstan-ignore property.onlyWritten (read as the process's correlation)

            #[Start]
            public function onOrderPlaced(OrderPlaced $event): void
            {
                $this->orderId = $event->orderId;

                throw new \RuntimeException('Stock service unavailable.');
            }

            #[Step(correlate: 'orderId')]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion();
            }
        });

        try {
            $process->handle(new OrderPlaced('order-1', 1));
        } catch (\RuntimeException) {
        }

        self::assertFalse($process->isCorrelatedWith(Correlation::of('orderId', 'order-1')));
    }

    private static function reservationAwaitingStock(): ProcessInstance
    {
        return ProcessInstance::of(new #[Process] class () {
            private ?string $orderId = null; // @phpstan-ignore property.onlyWritten (read as the process's correlation)

            #[Start]
            public function onOrderPlaced(OrderPlaced $event): ReserveStock
            {
                $this->orderId = $event->orderId;

                return new ReserveStock($event->orderId, $event->quantity);
            }

            #[Step(correlate: 'orderId')]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion(new ShipOrder($event->orderId));
            }
        });
    }
}
