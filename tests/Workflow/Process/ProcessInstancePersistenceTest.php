<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process;

use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferBooked;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferRequested;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPaying;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderShipping;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\Reminding;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\RequestBankTransfer;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use DomainEngine\Library\Workflow\Process\ProcessInstance;
use DomainEngine\Library\Workflow\Process\ProcessSnapshot;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use TypeError;

/**
 * A #[Persistent] process waits between events as a snapshot and continues on a new object.
 */
final class ProcessInstancePersistenceTest extends TestCase
{
    #[Test]
    public function aStoredProcessContinuesOnANewObject(): void
    {
        $process = ProcessInstance::of(new PrepaidOrderFulfilling());
        $process->handle(new OrderPlaced('order-1', 2));
        self::assertEquals([new RequestBankTransfer('order-1')], $process->releaseMessages());

        $stored = unserialize(serialize($process->snapshot()));
        self::assertInstanceOf(ProcessSnapshot::class, $stored);

        $daysLater = ProcessInstance::restored(new PrepaidOrderFulfilling(), $stored);
        $daysLater->handle(new BankTransferReceived('order-1'));

        self::assertEquals([new ReserveStock('order-1', 2)], $daysLater->releaseMessages());
        self::assertTrue($daysLater->hasCompleted());
    }

    #[Test]
    public function aSnapshotHoldsWhatTheProcessNeedsToContinue(): void
    {
        self::assertEquals(
            new ProcessSnapshot(
                PrepaidOrderFulfilling::class,
                [Correlation::of('orderId', 'order-1')],
                ['orderId' => 'order-1', 'quantity' => 2],
                new: true,
            ),
            self::waitingForTransfer()->snapshot(),
        );
    }

    #[Test]
    public function aSnapshotHoldsTheCorrelationsLearnedWhileRunning(): void
    {
        $process = ProcessInstance::of(new PrepaidOrderShipping());
        $process->handle(new OrderPlaced('order-1', 2));
        $process->handle(new BankTransferRequested('order-1', 'transfer-1'));
        $process->releaseMessages();

        $snapshot = $process->snapshot();

        self::assertEquals([Correlation::of('orderId', 'order-1'), Correlation::of('transferId', 'transfer-1')], $snapshot->correlations);
        self::assertSame(['orderId' => 'order-1', 'quantity' => 2, 'transferId' => 'transfer-1'], $snapshot->state);

        $restored = ProcessInstance::restored(new PrepaidOrderShipping(), $snapshot);
        $restored->handle(new BankTransferBooked('transfer-1'));
        self::assertTrue($restored->isCorrelatedWith(Correlation::of('transferId', 'transfer-1')));
    }

    #[Test]
    public function theStateIsMadeOfThePropertiesTheProcessChangesIncludingInherited(): void
    {
        $process = ProcessInstance::of(new #[Process(), Persistent] class (new stdClass()) extends Reminding {
            public static int $instances = 0;

            private readonly string $channel; // @phpstan-ignore property.onlyWritten (only its absence from the state matters)

            private ?string $orderId = null; // @phpstan-ignore property.onlyWritten (read by snapshot())

            public function __construct(
                private stdClass $mailer, // @phpstan-ignore property.onlyWritten (a dependency even without readonly)
            ) {
                $this->channel = 'email';
            }

            #[Start(correlate: 'orderId')]
            public function onOrderPlaced(OrderPlaced $event): void
            {
                $this->orderId = $event->orderId;
                $this->remind();
            }

            #[Step(correlate: 'orderId')]
            public function onBankTransferReceived(BankTransferReceived $event): Completion
            {
                return new Completion();
            }
        });
        $process->handle(new OrderPlaced('order-1', 1));

        self::assertSame(['orderId' => 'order-1', 'reminders' => 1], $process->snapshot()->state);
    }

    #[Test]
    public function aStatePropertyAddedAfterStoringStartsFromItsDefault(): void
    {
        $process = ProcessInstance::restored(new PrepaidOrderFulfilling(), new ProcessSnapshot(
            PrepaidOrderFulfilling::class,
            [Correlation::of('orderId', 'order-1')],
            ['orderId' => 'order-1'],
        ));

        $process->handle(new BankTransferReceived('order-1'));

        self::assertEquals([new ReserveStock('order-1', 0)], $process->releaseMessages());
    }

    #[Test]
    public function onlyAPersistentProcessCanBeStored(): void
    {
        $process = ProcessInstance::of(new OrderPaying());
        $process->handle(new OrderPlaced('order-1', 1));
        $process->releaseMessages();

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('is not #[Persistent], so it cannot be stored');

        $process->snapshot();
    }

    #[Test]
    public function aCompletedProcessIsNotStored(): void
    {
        $process = self::waitingForTransfer();
        $process->handle(new BankTransferReceived('order-1'));
        $process->releaseMessages();

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('is not running, so there is nothing to store: a completed process is removed from the store');

        $process->snapshot();
    }

    #[Test]
    public function aFailedProcessIsNotStored(): void
    {
        $process = ProcessInstance::of(new #[Process(), Persistent] class () {
            #[Start(correlate: 'orderId')]
            public function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'orderId')]
            public function onBankTransferReceived(BankTransferReceived $event): Completion
            {
                throw new RuntimeException('Bank unavailable.');
            }
        });
        $process->handle(new OrderPlaced('order-1', 1));

        try {
            $process->handle(new BankTransferReceived('order-1'));
        } catch (RuntimeException) {
        }

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('failed in onBankTransferReceived(BankTransferReceived), so it cannot be stored');

        $process->snapshot();
    }

    #[Test]
    public function messagesAreReleasedBeforeTheProcessIsStored(): void
    {
        $process = ProcessInstance::of(new PrepaidOrderFulfilling());
        $process->handle(new OrderPlaced('order-1', 2));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has unreleased messages');

        $process->snapshot();
    }

    #[Test]
    public function anUncorrelatedProcessCannotBeStored(): void
    {
        $process = ProcessInstance::of(new #[Process(), Persistent] class () {
            #[Start]
            public function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'orderId')]
            public function onBankTransferReceived(BankTransferReceived $event): Completion
            {
                return new Completion();
            }
        });
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('is not correlated by "orderId", the property its correlated steps use, so no event could find it once stored');

        $process->snapshot();
    }

    #[Test]
    public function aProcessCorrelatedOnlyByAPropertyItsStepsDoNotUseCannotBeStored(): void
    {
        $process = ProcessInstance::of(new #[Process(), Persistent] class () {
            #[Start(correlate: 'orderId')]
            public function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'transferId')]
            public function onBankTransferBooked(BankTransferBooked $event): Completion
            {
                return new Completion();
            }
        });
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('is not correlated by "transferId", the property its correlated steps use');

        $process->snapshot();
    }

    #[Test]
    public function aSnapshotIsNewUnlessTheProcessWasRestored(): void
    {
        $process = self::waitingForTransfer();
        $first = $process->snapshot();
        $restored = ProcessInstance::restored(new PrepaidOrderFulfilling(), $first);

        self::assertTrue($first->new);
        self::assertTrue($process->snapshot()->new, 'taking a snapshot again, e.g. to retry a failed save');
        self::assertFalse($restored->snapshot()->new);
    }

    #[Test]
    public function aSnapshotThatCannotBeRestoredGivesNoInstance(): void
    {
        $snapshot = self::waitingForTransfer()->snapshot();
        $corrupt = new ProcessSnapshot($snapshot->process, $snapshot->correlations, ['quantity' => 'two']);

        $this->expectException(TypeError::class);

        ProcessInstance::restored(new PrepaidOrderFulfilling(), $corrupt);
    }

    #[Test]
    public function aSnapshotIsRestoredIntoItsOwnProcessOnly(): void
    {
        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('cannot be restored from a snapshot of ' . PrepaidOrderFulfilling::class);

        ProcessInstance::restored(new OrderFulfilling(), self::waitingForTransfer()->snapshot());
    }

    private static function waitingForTransfer(): ProcessInstance
    {
        $process = ProcessInstance::of(new PrepaidOrderFulfilling());
        $process->handle(new OrderPlaced('order-1', 2));
        $process->releaseMessages();

        return $process;
    }
}
