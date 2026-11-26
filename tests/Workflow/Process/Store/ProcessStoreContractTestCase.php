<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Store;

use DomainEngine\Library\Tests\Workflow\Process\Fixture\DeliveryWindow;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderNumber;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPaying;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\CorrelationTaken;
use DomainEngine\Library\Workflow\Process\Exception\ProcessAlreadyStored;
use DomainEngine\Library\Workflow\Process\ProcessSnapshot;
use DomainEngine\Library\Workflow\Process\ProcessStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The contract every ProcessStore fulfils. Extend it with the store under test.
 */
abstract class ProcessStoreContractTestCase extends TestCase
{
    abstract protected function store(): ProcessStore;

    #[Test]
    public function aStoredProcessIsFoundByEachOfItsCorrelations(): void
    {
        $store = $this->store();
        $store->save(self::waiting(new: true, correlations: [self::order('order-1'), self::transfer('transfer-1')]));

        self::assertNotNull($store->find(PrepaidOrderFulfilling::class, self::order('order-1')));
        self::assertNotNull($store->find(PrepaidOrderFulfilling::class, self::transfer('transfer-1')));
    }

    #[Test]
    public function aProcessIsReadBackWithItsStateAsAContinuedOne(): void
    {
        $store = $this->store();
        $state = ['orderId' => 'order-1', 'number' => OrderNumber::of(42), 'window' => new DeliveryWindow('09:00', '12:00')];
        $store->save(self::waiting(new: true, state: $state));

        $found = $store->find(PrepaidOrderFulfilling::class, self::order('order-1'));

        self::assertEquals(
            new ProcessSnapshot(PrepaidOrderFulfilling::class, [self::order('order-1')], $state),
            $found,
        );
    }

    #[Test]
    public function aProcessIsFoundOnlyUnderItsOwnClassWithItsOwnCorrelations(): void
    {
        $store = $this->store();
        $store->save(self::waiting(new: true));

        self::assertNull($store->find(PrepaidOrderFulfilling::class, self::order('order-2')));
        self::assertNull($store->find(OrderPaying::class, self::order('order-1')));
    }

    #[Test]
    public function savingAContinuedProcessReplacesItWithItsNewCorrelations(): void
    {
        $store = $this->store();
        $store->save(self::waiting(new: true, state: ['quantity' => 2]));

        $store->save(self::waiting(
            new: false,
            correlations: [self::order('order-1'), self::transfer('transfer-1')],
            state: ['quantity' => 3],
        ));

        self::assertSame(['quantity' => 3], $store->find(PrepaidOrderFulfilling::class, self::transfer('transfer-1'))?->state);
        self::assertSame(['quantity' => 3], $store->find(PrepaidOrderFulfilling::class, self::order('order-1'))?->state);
    }

    #[Test]
    public function aNewProcessWhoseCorrelationIsTakenIsRefused(): void
    {
        $store = $this->store();
        $store->save(self::waiting(new: true, state: ['quantity' => 2]));

        try {
            $store->save(self::waiting(new: true, state: ['quantity' => 5]));
            self::fail('A second new process with the same correlation was expected to be refused.');
        } catch (ProcessAlreadyStored $refused) {
            self::assertStringContainsString('correlated with orderId=order-1 is already stored', $refused->getMessage());
        }

        self::assertSame(['quantity' => 2], $store->find(PrepaidOrderFulfilling::class, self::order('order-1'))?->state);
    }

    #[Test]
    public function aContinuedProcessCannotTakeTheCorrelationOfAnotherStoredProcess(): void
    {
        $store = $this->store();
        $store->save(self::waiting(new: true, state: ['quantity' => 2]));
        $store->save(self::waiting(new: true, correlations: [self::order('order-2'), self::transfer('transfer-1')]));

        try {
            $store->save(self::waiting(
                new: false,
                correlations: [self::order('order-1'), self::transfer('transfer-1')],
                state: ['quantity' => 3],
            ));
            self::fail('Taking the correlation of another stored process was expected to be refused.');
        } catch (CorrelationTaken $refused) {
            self::assertStringContainsString('correlated with transferId=transfer-1: another stored process', $refused->getMessage());
        }

        self::assertSame(['quantity' => 2], $store->find(PrepaidOrderFulfilling::class, self::order('order-1'))?->state);
        $other = $store->find(PrepaidOrderFulfilling::class, self::transfer('transfer-1'));
        self::assertNotNull($other);
        self::assertEquals([self::order('order-2'), self::transfer('transfer-1')], $other->correlations);
    }

    #[Test]
    public function aRemovedProcessIsForgottenUnderAllItsCorrelations(): void
    {
        $store = $this->store();
        $store->save(self::waiting(new: true, correlations: [self::order('order-1'), self::transfer('transfer-1')]));

        $store->remove(PrepaidOrderFulfilling::class, self::order('order-1'));

        self::assertNull($store->find(PrepaidOrderFulfilling::class, self::order('order-1')));
        self::assertNull($store->find(PrepaidOrderFulfilling::class, self::transfer('transfer-1')));
    }

    #[Test]
    public function aRemovedProcessFreesItsCorrelationsForANewOne(): void
    {
        $store = $this->store();
        $store->save(self::waiting(new: true, state: ['quantity' => 2]));
        $store->remove(PrepaidOrderFulfilling::class, self::order('order-1'));

        $store->save(self::waiting(new: true, state: ['quantity' => 5]));

        self::assertSame(['quantity' => 5], $store->find(PrepaidOrderFulfilling::class, self::order('order-1'))?->state);
    }

    /**
     * @param list<Correlation>|null $correlations
     * @param array<string, mixed> $state
     */
    protected static function waiting(bool $new, ?array $correlations = null, array $state = ['quantity' => 2]): ProcessSnapshot
    {
        return new ProcessSnapshot(
            PrepaidOrderFulfilling::class,
            $correlations ?? [self::order('order-1')],
            $state,
            $new,
        );
    }

    protected static function order(string $orderId): Correlation
    {
        return Correlation::of('orderId', $orderId);
    }

    protected static function transfer(string $transferId): Correlation
    {
        return Correlation::of('transferId', $transferId);
    }
}
