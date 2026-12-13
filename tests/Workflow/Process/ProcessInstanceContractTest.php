<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process;

use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\CustomerRegistered;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderAmended;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderConfirming;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Process\Exception\InvalidProcessDefinition;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use DomainEngine\Library\Workflow\Process\ProcessInstance;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * Events and decisions a process instance refuses, so that whoever drives it cannot break its lifecycle.
 */
final class ProcessInstanceContractTest extends TestCase
{
    #[Test]
    public function onlyAProcessCanBeAProcessInstance(): void
    {
        $this->expectException(InvalidProcessDefinition::class);
        $this->expectExceptionMessage('stdClass cannot be used as a process: it must be a concrete class marked #[' . Process::class . '] itself');

        ProcessInstance::of(new stdClass());
    }

    #[Test]
    public function anEventWithoutHandlerIsRefused(): void
    {
        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has no handler for ' . CustomerRegistered::class);

        ProcessInstance::of(new OrderFulfilling())->handle(new CustomerRegistered());
    }

    #[Test]
    public function aStartedProcessCannotStartAgain(): void
    {
        $process = ProcessInstance::of(new OrderFulfilling());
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

        ProcessInstance::of(new OrderFulfilling())->handle(new StockReserved('order-1'));
    }

    #[Test]
    public function nothingReachesACompletedProcess(): void
    {
        $process = ProcessInstance::of(new OrderConfirming());
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has completed and cannot handle onOrderPlaced(OrderPlaced)');

        $process->handle(new OrderPlaced('order-1', 1));
    }

    #[Test]
    public function aCompletedProcessSaysSoWhateverItsEventCarries(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            #[Start(correlate: 'orderId')]
            public function onOrderPlaced(OrderPlaced $event): Completion
            {
                return new Completion();
            }

            #[Step(correlate: 'orderId')]
            public function onOrderAmended(OrderAmended $event): void
            {
            }
        });
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has completed and cannot handle onOrderAmended(OrderAmended)');

        $process->handle(new OrderAmended(4.2));
    }

    #[Test]
    public function anEventCannotReachAProcessWhileOneOfItsHandlersIsExecuting(): void
    {
        $process = new #[Process] class () {
            public ?ProcessInstance $instance = null;

            #[Start]
            public function onOrderPlaced(OrderPlaced $event): void
            {
                $this->instance?->handle(new StockReserved($event->orderId));
            }

            #[Step]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion();
            }
        };
        $process->instance = ProcessInstance::of($process);

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('received onStockReserved(StockReserved) while still executing onOrderPlaced(OrderPlaced)');

        $process->instance->handle(new OrderPlaced('order-1', 1));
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
        $process = new #[Process(), Persistent] class ($method) {
            public ?ProcessInstance $instance = null;

            public function __construct(private readonly string $driving)
            {
            }

            #[Start(correlate: 'orderId')]
            public function onOrderPlaced(OrderPlaced $event): ReserveStock
            {
                $this->instance?->{$this->driving}();

                return new ReserveStock($event->orderId, $event->quantity);
            }

            #[Step(correlate: 'orderId')]
            public function onBankTransferReceived(BankTransferReceived $event): Completion
            {
                return new Completion();
            }
        };
        $process->instance = ProcessInstance::of($process);

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('::' . $method . '() cannot be called while onOrderPlaced(OrderPlaced) is executing');

        $process->instance->handle(new OrderPlaced('order-1', 1));
    }

    #[Test]
    public function aHandlerThatFailedIsNoLongerExecuting(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            #[Start]
            public function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step]
            public function onStockReserved(StockReserved $event): Completion
            {
                throw new RuntimeException('Reservation lost.');
            }
        });
        $process->handle(new OrderPlaced('order-1', 1));

        try {
            $process->handle(new StockReserved('order-1'));
            self::fail('The failure of the handler was expected to propagate.');
        } catch (RuntimeException $failure) {
            self::assertSame('Reservation lost.', $failure->getMessage());
        }

        self::assertSame([], $process->releaseMessages());
    }

    #[Test]
    public function aGeneratorHandlerYieldsOnlyMessages(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            /** @return iterable<ReserveStock|Completion> */
            #[Start]
            public function onOrderPlaced(OrderPlaced $event): iterable
            {
                yield new ReserveStock($event->orderId, $event->quantity);
                yield new Completion();
            }

            #[Step]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion();
            }
        });

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('decided ' . Completion::class . ' in onOrderPlaced(OrderPlaced), which is no decision');

        $process->handle(new OrderPlaced('order-1', 1));
    }

    #[Test]
    public function aGeneratorHandlerReturnsNothing(): void
    {
        $process = ProcessInstance::of(new #[Process] class () {
            /** @return Generator<int, ReserveStock, mixed, string> */
            #[Start]
            public function onOrderPlaced(OrderPlaced $event): iterable
            {
                yield new ReserveStock($event->orderId, $event->quantity);

                return 'done';
            }

            #[Step]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion();
            }
        });

        try {
            $process->handle(new OrderPlaced('order-1', 1));
            self::fail('A value returned by a generator handler was expected to be refused.');
        } catch (ProcessContractViolation $refused) {
            self::assertStringContainsString('decided string in onOrderPlaced(OrderPlaced), which is no decision', $refused->getMessage());
        }

        self::assertSame([], $process->releaseMessages(), 'what the handler yielded before is discarded with it');
    }
}
