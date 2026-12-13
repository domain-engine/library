<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Synchronous;

use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\CancelOrder;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ChargePayment;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderConfirming;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPaying;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderRejected;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PaymentCharged;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\SendOrderConfirmation;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ShipOrder;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockUnavailable;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Process managers driven synchronously: a whole process runs within the event that starts it.
 */
final class SynchronousProcessManagersTest extends TestCase
{
    #[Test]
    public function aMultiStepProcessCompletesWithinTheEventThatStartedIt(): void
    {
        $application = self::fulfilment()
            ->handles(ReserveStock::class, static fn (ReserveStock $command): array => [new StockReserved($command->orderId)])
            ->handles(ChargePayment::class, static fn (ChargePayment $command): array => [new PaymentCharged($command->orderId)]);

        $application->happened(new OrderPlaced('order-1', 2));

        self::assertEquals([
            new ReserveStock('order-1', 2),
            new ChargePayment('order-1'),
            new ShipOrder('order-1'),
        ], $application->dispatched());
    }

    #[Test]
    public function nestedInstancesReceiveOnlyTheEventsTheirOwnCommandsCaused(): void
    {
        $application = self::fulfilment()
            ->handles(ReserveStock::class, self::reserveStockPlacingAPartOfTheBundle(...))
            ->handles(ChargePayment::class, static fn (ChargePayment $command): array => [new PaymentCharged($command->orderId)]);

        $application->happened(new OrderPlaced('bundle', 3));

        self::assertEquals([
            new ReserveStock('bundle', 3),
            new ReserveStock('bundle-part', 1),
            new ChargePayment('bundle-part'),
            new ShipOrder('bundle-part'),
            new ChargePayment('bundle'),
            new ShipOrder('bundle'),
        ], $application->dispatched());
    }

    #[Test]
    public function aCorrelatedStepReachesOnlyTheInstanceItBelongsTo(): void
    {
        $application = new InMemoryApplication([OrderPaying::class => static fn (): OrderPaying => new OrderPaying()]);
        $application->handles(ChargePayment::class, static fn (ChargePayment $command): array => [
            new PaymentCharged('another-order'),
            new PaymentCharged($command->orderId),
        ]);

        $application->happened(new OrderPlaced('order-1', 1));

        self::assertEquals([
            new ChargePayment('order-1'),
            new ShipOrder('order-1'),
        ], $application->dispatched());
    }

    #[Test]
    public function integrationEventsAreDispatchedInTheOrderTheyWereDecidedAmongCommands(): void
    {
        $application = self::fulfilment()
            ->handles(ReserveStock::class, static fn (ReserveStock $command): array => [new StockUnavailable($command->orderId)]);

        $application->happened(new OrderPlaced('order-1', 2));

        self::assertEquals([
            new ReserveStock('order-1', 2),
            new CancelOrder('order-1'),
            new OrderRejected('order-1'),
        ], $application->dispatched());
    }

    #[Test]
    public function anEventStartsEachProcessThatReactsToItInTheOrderTheyAreRegistered(): void
    {
        $application = new InMemoryApplication([
            OrderConfirming::class => static fn (): OrderConfirming => new OrderConfirming(),
            OrderPaying::class => static fn (): OrderPaying => new OrderPaying(),
        ]);
        $application->handles(ChargePayment::class, static fn (ChargePayment $command): array => [new PaymentCharged($command->orderId)]);

        $application->happened(new OrderPlaced('order-1', 1));

        self::assertEquals([
            new SendOrderConfirmation('order-1'),
            new ChargePayment('order-1'),
            new ShipOrder('order-1'),
        ], $application->dispatched());
    }

    #[Test]
    public function aCausalStepNoRunningProcessCausedIsIgnored(): void
    {
        $application = self::fulfilment();

        $application->happened(new StockReserved('order-1'));

        self::assertSame([], $application->dispatched());
    }

    #[Test]
    public function aFailureReachesWhoeverDispatchedTheEvent(): void
    {
        $application = self::fulfilment()
            ->handles(ReserveStock::class, static fn (ReserveStock $command): array => [new StockReserved($command->orderId)])
            ->handles(ChargePayment::class, static fn (): never => throw new RuntimeException('Payment provider unavailable.'));

        try {
            $application->happened(new OrderPlaced('order-1', 2));
            self::fail('The failure was expected to propagate.');
        } catch (RuntimeException $failure) {
            self::assertSame('Payment provider unavailable.', $failure->getMessage());
        }

        self::assertEquals([new ReserveStock('order-1', 2), new ChargePayment('order-1')], $application->dispatched());
    }

    #[Test]
    public function aProcessThatDoesNotCompleteIsReportedWhereItStarted(): void
    {
        $application = self::fulfilment()
            ->handles(ReserveStock::class, static fn (ReserveStock $command): array => [new StockReserved($command->orderId)]);

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has not completed; last handled: onStockReserved(StockReserved).');

        $application->happened(new OrderPlaced('order-1', 2));
    }

    /**
     * Reserving a bundle places an order for its part, which is fulfilled by its own process instance.
     *
     * @return list<DomainEvent>
     */
    private static function reserveStockPlacingAPartOfTheBundle(ReserveStock $command): array
    {
        if ('bundle' !== $command->orderId) {
            return [new StockReserved($command->orderId)];
        }

        return [new OrderPlaced('bundle-part', 1), new StockReserved('bundle')];
    }

    private static function fulfilment(): InMemoryApplication
    {
        return new InMemoryApplication([OrderFulfilling::class => static fn (): OrderFulfilling => new OrderFulfilling()]);
    }
}
