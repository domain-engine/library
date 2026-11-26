<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Store;

use Closure;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\DeliveryWindow;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderNumber;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Workflow\Process\Exception\CorrelationTaken;
use DomainEngine\Library\Workflow\Process\Exception\ProcessAlreadyStored;
use DomainEngine\Library\Workflow\Process\ProcessStore;
use LogicException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Test;

/**
 * PdoProcessStore against one database: the store contract, what the database must compare and hold, and the locking
 * that keeps a correlation to one process while events are processed concurrently. Each test starts with empty tables.
 */
abstract class PdoProcessStoreTestCase extends ProcessStoreContractTestCase
{
    /**
     * The test database is configured by PROCESS_STORE_<prefix>_DSN, _USER and _PASSWORD; its tests are skipped while
     * the DSN is not set. Null for a database the test case sets up itself, by overriding database().
     */
    protected function environmentPrefix(): ?string
    {
        return null;
    }

    /**
     * @return array{string, ?string, ?string} DSN, user and password of the test database
     */
    protected function database(): array
    {
        $variable = 'PROCESS_STORE_' . $this->environmentPrefix() . '_';

        return [
            (string) getenv($variable . 'DSN'),
            getenv($variable . 'USER') ?: null,
            getenv($variable . 'PASSWORD') ?: null,
        ];
    }

    /**
     * @return list<string>
     */
    abstract protected function schema(): array;

    /**
     * Whether find() locks rows. SQLite locks the whole database instead, for a transaction begun with BEGIN IMMEDIATE.
     */
    protected function locksRows(): bool
    {
        return true;
    }

    protected function setUp(): void
    {
        $prefix = $this->environmentPrefix();

        if (null !== $prefix && false === getenv('PROCESS_STORE_' . $prefix . '_DSN')) {
            self::markTestSkipped(sprintf('Set PROCESS_STORE_%s_DSN to run the store against this database.', $prefix));
        }

        $pdo = $this->connect();
        $pdo->exec('DROP TABLE IF EXISTS process_correlations');
        $pdo->exec('DROP TABLE IF EXISTS process_snapshots');

        foreach ($this->schema() as $table) {
            $pdo->exec($table);
        }
    }

    protected function store(): ProcessStore
    {
        return $this->storeRestoring([OrderNumber::class, DeliveryWindow::class]);
    }

    #[Test]
    public function lookupsCompareCorrelationValuesExactly(): void
    {
        $store = $this->store();

        foreach (['abc' => 1, 'ABC' => 2, 'àbc' => 3] as $orderId => $quantity) {
            $store->save(self::waiting(true, [self::order($orderId)], ['quantity' => $quantity]));
        }

        self::assertSame(['quantity' => 1], $store->find(PrepaidOrderFulfilling::class, self::order('abc'))?->state);
        self::assertSame(['quantity' => 2], $store->find(PrepaidOrderFulfilling::class, self::order('ABC'))?->state);
        self::assertSame(['quantity' => 3], $store->find(PrepaidOrderFulfilling::class, self::order('àbc'))?->state);
    }

    #[Test]
    public function aLargeStateIsStoredWhole(): void
    {
        $store = $this->store();
        $state = ['lines' => str_repeat('order line ', 20_000)];
        $store->save(self::waiting(true, [self::order('order-1')], $state));

        self::assertSame($state, $store->find(PrepaidOrderFulfilling::class, self::order('order-1'))?->state);
    }

    #[Test]
    public function aStoredObjectOfAClassThatIsNotAStateClassIsRefused(): void
    {
        $store = $this->storeRestoring([OrderNumber::class]);
        $store->save(self::waiting(true, [self::order('order-1')], ['window' => [new DeliveryWindow('09:00', '12:00')]]));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('holds a ' . DeliveryWindow::class . ', which is not among the state classes');

        $store->find(PrepaidOrderFulfilling::class, self::order('order-1'));
    }

    #[Test]
    public function aStartSavedConcurrentlyWithTheSameCorrelationIsRefusedByTheKey(): void
    {
        $competing = $this->storeRestoring([]);
        $store = $this->storeInterruptedBy(static function () use ($competing): void {
            $competing->save(self::waiting(true, [self::order('order-1')], ['quantity' => 5]));
        });

        try {
            $store->save(self::waiting(true, [self::order('order-1')], ['quantity' => 2]));
            self::fail('The second of two concurrent starts was expected to be refused.');
        } catch (ProcessAlreadyStored $refused) {
            self::assertStringContainsString('correlated with orderId=order-1 is already stored', $refused->getMessage());
        }

        self::assertSame(['quantity' => 5], $competing->find(PrepaidOrderFulfilling::class, self::order('order-1'))?->state);
    }

    #[Test]
    public function aCorrelationTakenConcurrentlyByAnotherProcessIsRefusedByTheKey(): void
    {
        $competing = $this->storeRestoring([]);
        $competing->save(self::waiting(true, [self::order('order-1')], ['quantity' => 2]));
        $store = $this->storeInterruptedBy(static function () use ($competing): void {
            $competing->save(self::waiting(true, [self::order('order-2'), self::transfer('transfer-1')], ['quantity' => 5]));
        });

        $this->expectException(CorrelationTaken::class);
        $this->expectExceptionMessage('correlated with transferId=transfer-1: another stored process');

        $store->save(self::waiting(false, [self::order('order-1'), self::transfer('transfer-1')], ['quantity' => 3]));
    }

    #[Test]
    public function aFoundProcessStaysLockedUntilItsTransactionEnds(): void
    {
        $this->requireRowLocks();
        $this->store()->save(self::waiting(true, [self::order('order-1')], ['quantity' => 2]));
        $other = $this->concurrentTransaction('continue');
        $pdo = $this->connect();
        $pdo->beginTransaction();

        $started = hrtime(true);

        $found = (new PdoProcessStore($pdo))->find(PrepaidOrderFulfilling::class, self::order('order-1'));
        $waited = (hrtime(true) - $started) / 1e9;
        $pdo->commit();
        $other();

        self::assertGreaterThan(0.5, $waited, 'find() was expected to wait for the transaction holding the process.');
        self::assertSame(['quantity' => 3], $found?->state, 'find() was expected to see what that transaction stored.');
    }

    #[Test]
    public function aConcurrentStartIsRefusedOnceTheFirstCommits(): void
    {
        $this->requireRowLocks();
        $other = $this->concurrentTransaction('start');
        $pdo = $this->connect();
        $pdo->beginTransaction();
        $started = hrtime(true);

        try {
            (new PdoProcessStore($pdo))->save(self::waiting(true, [self::order('order-1')], ['quantity' => 2]));
            self::fail('The second of two concurrent starts was expected to be refused.');
        } catch (ProcessAlreadyStored $refused) {
            self::assertGreaterThan(0.5, (hrtime(true) - $started) / 1e9, 'save() was expected to wait for the first start.');
            self::assertStringContainsString('correlated with orderId=order-1 is already stored', $refused->getMessage());
        } finally {
            $pdo->rollBack();
            $other();
        }

        self::assertSame(['quantity' => 5], $this->store()->find(PrepaidOrderFulfilling::class, self::order('order-1'))?->state);
    }

    protected function connect(): PDO
    {
        return new PDO(...$this->database());
    }

    /**
     * @param list<class-string> $stateClasses
     */
    private function storeRestoring(array $stateClasses): PdoProcessStore
    {
        return new PdoProcessStore($this->connect(), $stateClasses);
    }

    /**
     * A store whose $competitor runs once, on another connection, just before it inserts its first correlation: when
     * its lookups found the correlations free, and no lock can protect what does not exist yet.
     *
     * @param Closure(): void $competitor
     */
    private function storeInterruptedBy(Closure $competitor): PdoProcessStore
    {
        [$dsn, $user, $password] = $this->database();

        $pdo = new class ($dsn, $user, $password, $competitor) extends PDO {
            /**
             * @param (Closure(): void)|null $competitor
             */
            public function __construct(string $dsn, ?string $user, ?string $password, private ?Closure $competitor)
            {
                parent::__construct($dsn, $user, $password);
            }

            /**
             * @param array<int|string, mixed> $options
             */
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $competitor = $this->competitor;

                if (null !== $competitor && str_starts_with($query, 'INSERT INTO process_correlations')) {
                    $this->competitor = null;
                    $competitor();
                }

                return parent::prepare($query, $options);
            }
        };

        return new PdoProcessStore($pdo);
    }

    /**
     * Starts concurrent-transaction.php in its own PHP process and returns once that transaction holds its locks.
     *
     * @return Closure(): void waits for that transaction to commit
     */
    private function concurrentTransaction(string $action): Closure
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/concurrent-transaction.php', $action, ...array_map(strval(...), $this->database())],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (false === $process) {
            throw new LogicException('Cannot start the concurrent transaction.');
        }

        $ready = fgets($pipes[1]);

        if ("ready\n" !== $ready) {
            throw new LogicException('The concurrent transaction failed: ' . stream_get_contents($pipes[2]));
        }

        return static function () use ($process, $pipes): void {
            $errors = stream_get_contents($pipes[2]);

            if (0 !== proc_close($process)) {
                throw new LogicException('The concurrent transaction failed: ' . $errors);
            }
        };
    }

    private function requireRowLocks(): void
    {
        if (!$this->locksRows()) {
            self::markTestSkipped('The database locks no rows: a transaction begun with BEGIN IMMEDIATE locks all of it.');
        }
    }
}
