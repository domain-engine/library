<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Store;

use __PHP_Incomplete_Class;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\CorrelationConflict;
use DomainEngine\Library\Workflow\Process\ProcessSnapshot;
use DomainEngine\Library\Workflow\Process\ProcessStore;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use SplObjectStorage;

/**
 * Reference ProcessStore on native PDO, fit to copy into an application; tested on SQLite, MySQL 8.4 and PostgreSQL 17.
 * Create its tables with your migrations from SCHEMA, or from SCHEMA_MYSQL on MySQL. One row per waiting process holds
 * its serialized state, one row per correlation finds it. It runs in the caller's transaction and opens none.
 * It is not part of the library.
 *
 * Look up: docs/process-managers/adapter.md#store — the contract, locking, SQLite and MySQL
 */
final readonly class PdoProcessStore implements ProcessStore
{
    private string $lock;

    /**
     * SQLite and PostgreSQL: text compares exactly, as correlations do, and TEXT holds any state.
     */
    public const SCHEMA = [
        'CREATE TABLE process_snapshots (
            id CHAR(32) NOT NULL PRIMARY KEY,
            process VARCHAR(255) NOT NULL,
            state TEXT NOT NULL
        )',
        'CREATE TABLE process_correlations (
            process VARCHAR(255) NOT NULL,
            property VARCHAR(100) NOT NULL,
            value VARCHAR(255) NOT NULL,
            snapshot_id CHAR(32) NOT NULL REFERENCES process_snapshots (id),
            PRIMARY KEY (process, property, value)
        )',
    ];

    /**
     * MySQL / MariaDB: the default collations compare text ignoring case and accents, so "abc" would find the process
     * of "ABC"; utf8mb4_bin compares exactly. TEXT holds only 64 KB; LONGTEXT holds any state. MySQL ignores a
     * REFERENCES clause on a column, so the foreign key is declared on the table.
     */
    public const SCHEMA_MYSQL = [
        'CREATE TABLE process_snapshots (
            id CHAR(32) NOT NULL PRIMARY KEY,
            process VARCHAR(255) NOT NULL,
            state LONGTEXT NOT NULL
        ) DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin',
        'CREATE TABLE process_correlations (
            process VARCHAR(255) NOT NULL,
            property VARCHAR(100) NOT NULL,
            value VARCHAR(255) NOT NULL,
            snapshot_id CHAR(32) NOT NULL,
            PRIMARY KEY (process, property, value),
            FOREIGN KEY (snapshot_id) REFERENCES process_snapshots (id)
        ) DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin',
    ];

    /**
     * @param PDO $pdo in the default error mode, PDO::ERRMODE_EXCEPTION
     * @param list<class-string> $stateClasses the classes of the value objects your processes keep in their state.
     *        No other object is restored from the database, so whoever can write to it cannot make the store
     *        instantiate a class of their choice.
     */
    public function __construct(
        private PDO $pdo,
        private array $stateClasses = [],
    ) {
        $this->lock = 'sqlite' === $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) ? '' : ' FOR UPDATE';
    }

    public function find(string $process, Correlation $correlation): ?ProcessSnapshot
    {
        $id = $this->idOf($process, $correlation);

        if (null === $id) {
            return null;
        }

        return new ProcessSnapshot($process, $this->correlationsOf($id), $this->stateOf($id));
    }

    public function save(ProcessSnapshot $snapshot): void
    {
        $replaced = null;

        foreach ($snapshot->correlations as $correlation) {
            $id = $this->idOf($snapshot->process, $correlation);

            if (null === $id) {
                continue;
            }

            if ($snapshot->new || (null !== $replaced && $replaced !== $id)) {
                throw CorrelationConflict::of($snapshot, $correlation);
            }

            $replaced = $id;
        }

        if (null === $replaced) {
            $this->insert($snapshot);

            return;
        }

        $this->update($replaced, $snapshot);
    }

    public function remove(string $process, Correlation $correlation): void
    {
        $id = $this->idOf($process, $correlation);

        if (null === $id) {
            return;
        }

        $this->execute('DELETE FROM process_correlations WHERE snapshot_id = ?', [$id]);
        $this->execute('DELETE FROM process_snapshots WHERE id = ?', [$id]);
    }

    private function insert(ProcessSnapshot $snapshot): void
    {
        $id = bin2hex(random_bytes(16));

        $this->execute(
            'INSERT INTO process_snapshots (id, process, state) VALUES (?, ?, ?)',
            [$id, $snapshot->process, base64_encode(serialize($snapshot->state))],
        );
        $this->insertCorrelations($id, $snapshot);
    }

    /**
     * A process only ever gains correlations, so only its new ones are inserted. The rows of the others stay untouched:
     * a concurrent find() waits on such a row, and on PostgreSQL it finds nothing if that row was deleted meanwhile,
     * even if an equal one was inserted.
     */
    private function update(string $id, ProcessSnapshot $snapshot): void
    {
        $this->execute(
            'UPDATE process_snapshots SET state = ? WHERE id = ?',
            [base64_encode(serialize($snapshot->state)), $id],
        );
        $this->insertCorrelations($id, $snapshot, $this->correlationsOf($id));
    }

    /**
     * The lookups in save() found the correlations free; the primary key refuses one that a concurrent transaction
     * has taken since. On MySQL and PostgreSQL the insert waits for that transaction and fails only if it commits.
     *
     * @param list<Correlation> $stored correlations of the process that are stored already
     */
    private function insertCorrelations(string $id, ProcessSnapshot $snapshot, array $stored = []): void
    {
        foreach ($snapshot->correlations as $correlation) {
            if ($correlation->isAmong($stored)) {
                continue;
            }

            try {
                $this->execute(
                    'INSERT INTO process_correlations (process, property, value, snapshot_id) VALUES (?, ?, ?, ?)',
                    [$snapshot->process, $correlation->property, $correlation->value, $id],
                );
            } catch (PDOException $failure) {
                if (!self::violatesConstraint($failure)) {
                    throw $failure;
                }

                throw CorrelationConflict::of($snapshot, $correlation);
            }
        }
    }

    /**
     * SQLSTATE class 23: integrity constraint violation, the same on SQLite, MySQL and PostgreSQL.
     */
    private static function violatesConstraint(PDOException $failure): bool
    {
        $sqlState = $failure->errorInfo[0] ?? $failure->getCode();

        return is_string($sqlState) && str_starts_with($sqlState, '23');
    }

    private function idOf(string $process, Correlation $correlation): ?string
    {
        $id = $this->execute(
            'SELECT snapshot_id FROM process_correlations WHERE process = ? AND property = ? AND value = ?' . $this->lock,
            [$process, $correlation->property, $correlation->value],
        )->fetchColumn();

        if (false === $id) {
            return null;
        }

        return self::text($id);
    }

    /**
     * @return list<Correlation>
     */
    private function correlationsOf(string $id): array
    {
        $values = $this->execute(
            'SELECT property, value FROM process_correlations WHERE snapshot_id = ? ORDER BY property',
            [$id],
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $correlations = [];

        foreach ($values as $property => $value) {
            $correlations[] = Correlation::of((string) $property, self::text($value));
        }

        return $correlations;
    }

    /**
     * @return array<string, mixed>
     */
    private function stateOf(string $id): array
    {
        $stored = $this->execute('SELECT state FROM process_snapshots WHERE id = ?' . $this->lock, [$id])->fetchColumn();
        $serialized = base64_decode(self::text($stored), true);

        if (false === $serialized) {
            throw new LogicException(sprintf('The stored state of process %s is not base64.', $id));
        }

        $state = unserialize($serialized, ['allowed_classes' => $this->stateClasses]);

        if (!is_array($state)) {
            throw new LogicException(sprintf('The stored state of process %s is not an array.', $id));
        }

        self::assertRestored($state, $id);

        $named = [];

        foreach ($state as $property => $value) {
            $named[(string) $property] = $value;
        }

        return $named;
    }

    /**
     * unserialize() turns an object of a class that is not allowed into an __PHP_Incomplete_Class; refuse it by name
     * rather than hand the process a broken value.
     *
     * @param array<int|string, mixed>|object $value
     * @param SplObjectStorage<object, null> $seen the objects already checked, so a cycle among them ends
     */
    private static function assertRestored(array|object $value, string $id, SplObjectStorage $seen = new SplObjectStorage()): void
    {
        if ($value instanceof __PHP_Incomplete_Class) {
            throw new LogicException(sprintf(
                'The stored state of process %s holds a %s, which is not among the state classes the store was given.',
                $id,
                self::text(((array) $value)['__PHP_Incomplete_Class_Name'] ?? null),
            ));
        }

        if (is_object($value)) {
            if ($seen->contains($value)) {
                return;
            }

            $seen->attach($value);
        }

        foreach ((array) $value as $nested) {
            if (is_array($nested) || is_object($nested)) {
                self::assertRestored($nested, $id, $seen);
            }
        }
    }

    /**
     * @param list<string> $parameters
     */
    private function execute(string $sql, array $parameters): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);

        if (false === $statement) {
            throw new LogicException(sprintf('Cannot prepare: %s', $sql));
        }

        $statement->execute($parameters);

        return $statement;
    }

    private static function text(mixed $column): string
    {
        if (is_string($column)) {
            return $column;
        }

        throw new LogicException(sprintf('Expected a text column, got %s.', get_debug_type($column)));
    }
}
