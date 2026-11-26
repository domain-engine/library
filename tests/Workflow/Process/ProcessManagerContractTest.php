<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process;

use Closure;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\CustomerRegistered;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\DecidingOutsideOfHandlers;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderAmended;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderConfirming;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Events and decisions a process manager refuses, so that whoever drives it cannot break its lifecycle.
 */
final class ProcessManagerContractTest extends TestCase
{
    #[Test]
    public function anEventWithoutHandlerIsRefused(): void
    {
        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has no handler for ' . CustomerRegistered::class);

        (new OrderFulfilling())->handle(new CustomerRegistered());
    }

    #[Test]
    public function aStartedProcessCannotStartAgain(): void
    {
        $process = new OrderFulfilling();
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has already started and cannot start again with onOrderPlaced(OrderPlaced). Every start needs a new instance.');

        $process->handle(new OrderPlaced('order-2', 1));
    }

    #[Test]
    public function aStepCannotComeBeforeTheStart(): void
    {
        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has not started, so it cannot continue with onStockReserved(StockReserved)');

        (new OrderFulfilling())->handle(new StockReserved('order-1'));
    }

    #[Test]
    public function nothingReachesAnEndedProcess(): void
    {
        $process = new OrderConfirming();
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has ended and cannot handle onOrderPlaced(OrderPlaced)');

        $process->handle(new OrderPlaced('order-1', 1));
    }

    #[Test]
    public function anEndedProcessSaysSoWhateverItsEventCarries(): void
    {
        $process = new class () extends ProcessManager {
            #[Start(correlate: 'orderId')]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
                $this->end();
            }

            #[Step(correlate: 'orderId')]
            protected function onOrderAmended(OrderAmended $event): void
            {
            }
        };
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has ended and cannot handle onOrderAmended(OrderAmended)');

        $process->handle(new OrderAmended(4.2));
    }

    #[Test]
    public function anEventCannotReachAProcessWhileOneOfItsHandlersIsExecuting(): void
    {
        $process = new class () extends ProcessManager {
            #[Start]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
                $this->handle(new StockReserved($event->orderId));
            }

            #[Step]
            protected function onStockReserved(StockReserved $event): void
            {
                $this->end();
            }
        };

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('received onStockReserved(StockReserved) while still executing onOrderPlaced(OrderPlaced)');

        $process->handle(new OrderPlaced('order-1', 1));
    }

    /**
     * @return iterable<string, array{Closure(DecidingOutsideOfHandlers): void, string}>
     */
    public static function decisions(): iterable
    {
        yield 'send' => [static fn (DecidingOutsideOfHandlers $process) => $process->sendNow(), 'send'];
        yield 'publish' => [static fn (DecidingOutsideOfHandlers $process) => $process->publishNow(), 'publish'];
        yield 'end' => [static fn (DecidingOutsideOfHandlers $process) => $process->endNow(), 'end'];
        yield 'correlate' => [static fn (DecidingOutsideOfHandlers $process) => $process->correlateNow(), 'correlate'];
    }

    /**
     * @param Closure(DecidingOutsideOfHandlers): void $decide
     */
    #[Test]
    #[DataProvider('decisions')]
    public function decisionsCanOnlyBeMadeWhileAHandlerIsExecuting(Closure $decide, string $decision): void
    {
        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('::' . $decision . '() can only be called while a #[Start] or #[Step] handler is executing');

        $decide(new DecidingOutsideOfHandlers());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function drivingMethods(): iterable
    {
        yield 'releaseMessages' => ['releaseMessages'];
        yield 'snapshot' => ['snapshot'];
    }

    #[Test]
    #[DataProvider('drivingMethods')]
    public function whatDrivesAProcessCannotBeCalledFromItsOwnHandler(string $method): void
    {
        $process = new #[Persistent] class ($method) extends ProcessManager {
            public function __construct(private readonly string $driving)
            {
            }

            #[Start(correlate: 'orderId')]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
                $this->send(new ReserveStock($event->orderId, $event->quantity));
                $this->{$this->driving}();
            }

            #[Step(correlate: 'orderId')]
            protected function onBankTransferReceived(BankTransferReceived $event): void
            {
            }
        };

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('::' . $method . '() cannot be called while onOrderPlaced(OrderPlaced) is executing');

        $process->handle(new OrderPlaced('order-1', 1));
    }

    #[Test]
    public function aHandlerThatFailedIsNoLongerExecuting(): void
    {
        $process = new DecidingOutsideOfHandlers();
        $process->handle(new OrderPlaced('order-1', 1));

        try {
            $process->handle(new StockReserved('order-1'));
            self::fail('The failure of the handler was expected to propagate.');
        } catch (RuntimeException $failure) {
            self::assertSame('Reservation lost.', $failure->getMessage());
        }

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('::send() can only be called while a #[Start] or #[Step] handler is executing');

        $process->sendNow();
    }
}
