<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process;

use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferBooked;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPaying;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\Reminding;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\RequestBankTransfer;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Process\ProcessSnapshot;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * A #[Persistent] process waits between events as a snapshot and continues on a new instance.
 */
final class ProcessManagerPersistenceTest extends TestCase
{
    #[Test]
    public function aStoredProcessContinuesOnANewInstance(): void
    {
        $process = new PrepaidOrderFulfilling();
        $process->handle(new OrderPlaced('order-1', 2));
        self::assertEquals([new RequestBankTransfer('order-1')], $process->releaseMessages());

        $stored = unserialize(serialize($process->snapshot()));
        self::assertInstanceOf(ProcessSnapshot::class, $stored);

        $daysLater = new PrepaidOrderFulfilling();
        $daysLater->restore($stored);
        $daysLater->handle(new BankTransferReceived('order-1'));

        self::assertEquals([new ReserveStock('order-1', 2)], $daysLater->releaseMessages());
        self::assertTrue($daysLater->hasEnded());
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
    public function theStateIsMadeOfThePropertiesTheProcessChangesIncludingInherited(): void
    {
        $process = new #[Persistent] class (new stdClass()) extends Reminding {
            public static int $instances = 0;

            private readonly string $channel; // @phpstan-ignore property.onlyWritten (only its absence from the state matters)

            private ?string $orderId = null; // @phpstan-ignore property.onlyWritten (read by snapshot())

            public function __construct(
                private stdClass $mailer, // @phpstan-ignore property.onlyWritten (a dependency even without readonly)
            ) {
                $this->channel = 'email';
            }

            #[Start(correlate: 'orderId')]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
                $this->orderId = $event->orderId;
                $this->remind();
            }

            #[Step(correlate: 'orderId')]
            protected function onBankTransferReceived(BankTransferReceived $event): void
            {
                $this->end();
            }
        };
        $process->handle(new OrderPlaced('order-1', 1));

        self::assertSame(['orderId' => 'order-1', 'reminders' => 1], $process->snapshot()->state);
    }

    #[Test]
    public function aStatePropertyAddedAfterStoringStartsFromItsDefault(): void
    {
        $process = new PrepaidOrderFulfilling();
        $process->restore(new ProcessSnapshot(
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
        $process = new OrderPaying();
        $process->handle(new OrderPlaced('order-1', 1));
        $process->releaseMessages();

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('is not #[Persistent], so it cannot be stored');

        $process->snapshot();
    }

    #[Test]
    public function anEndedProcessIsNotStored(): void
    {
        $process = self::waitingForTransfer();
        $process->handle(new BankTransferReceived('order-1'));
        $process->releaseMessages();

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('is not running, so there is nothing to store');

        $process->snapshot();
    }

    #[Test]
    public function aFailedProcessIsNotStored(): void
    {
        $process = new #[Persistent] class () extends ProcessManager {
            #[Start(correlate: 'orderId')]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'orderId')]
            protected function onBankTransferReceived(BankTransferReceived $event): void
            {
                throw new RuntimeException('Bank unavailable.');
            }
        };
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
        $process = new PrepaidOrderFulfilling();
        $process->handle(new OrderPlaced('order-1', 2));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has unreleased messages');

        $process->snapshot();
    }

    #[Test]
    public function anUncorrelatedProcessCannotBeStored(): void
    {
        $process = new #[Persistent] class () extends ProcessManager {
            #[Start]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'orderId')]
            protected function onBankTransferReceived(BankTransferReceived $event): void
            {
            }
        };
        $process->handle(new OrderPlaced('order-1', 1));

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('is not correlated by "orderId", the property its correlated steps use, so no event could find it once stored');

        $process->snapshot();
    }

    #[Test]
    public function aProcessCorrelatedOnlyByAPropertyItsStepsDoNotUseCannotBeStored(): void
    {
        $process = new #[Persistent] class () extends ProcessManager {
            #[Start(correlate: 'orderId')]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'transferId')]
            protected function onBankTransferBooked(BankTransferBooked $event): void
            {
            }
        };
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
        $restored = new PrepaidOrderFulfilling();
        $restored->restore($first);

        self::assertTrue($first->new);
        self::assertTrue($process->snapshot()->new, 'taking a snapshot again, e.g. to retry a failed save');
        self::assertFalse($restored->snapshot()->new);
    }

    #[Test]
    public function aProcessThatCouldNotBeRestoredRefusesEvents(): void
    {
        $snapshot = self::waitingForTransfer()->snapshot();
        $corrupt = new ProcessSnapshot($snapshot->process, $snapshot->correlations, ['quantity' => 'two']);
        $process = new PrepaidOrderFulfilling();

        try {
            $process->restore($corrupt);
            self::fail('A state of the wrong type cannot be restored.');
        } catch (\TypeError) {
        }

        self::assertFalse($process->isCorrelatedWith(Correlation::of('orderId', 'order-1')));
        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('failed in restore() and cannot handle');

        $process->handle(new BankTransferReceived('order-1'));
    }

    #[Test]
    public function aSnapshotIsRestoredIntoANewInstanceOnly(): void
    {
        $snapshot = self::waitingForTransfer()->snapshot();

        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('has already started; a snapshot is restored into a new instance');

        self::waitingForTransfer()->restore($snapshot);
    }

    #[Test]
    public function aSnapshotIsRestoredIntoItsOwnProcessOnly(): void
    {
        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('cannot be restored from a snapshot of ' . PrepaidOrderFulfilling::class);

        (new OrderFulfilling())->restore(self::waitingForTransfer()->snapshot());
    }

    private static function waitingForTransfer(): PrepaidOrderFulfilling
    {
        $process = new PrepaidOrderFulfilling();
        $process->handle(new OrderPlaced('order-1', 2));
        $process->releaseMessages();

        return $process;
    }
}
