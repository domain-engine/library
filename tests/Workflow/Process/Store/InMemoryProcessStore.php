<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Store;

use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\CorrelationConflict;
use DomainEngine\Library\Workflow\Process\ProcessSnapshot;
use DomainEngine\Library\Workflow\Process\ProcessStore;
use LogicException;

/**
 * Test double of a ProcessStore. Snapshots are kept serialized, as a database would keep them,
 * so nothing can depend on the identity of the stored objects. It lives in one PHP process, so find()
 * has nothing to lock.
 */
final class InMemoryProcessStore implements ProcessStore
{
    /** @var array<int, string> serialized snapshots */
    private array $stored = [];

    public function find(string $process, Correlation $correlation): ?ProcessSnapshot
    {
        $index = $this->indexOf($process, $correlation);

        if (null === $index) {
            return null;
        }

        return self::unserialized($this->stored[$index]);
    }

    public function save(ProcessSnapshot $snapshot): void
    {
        $replaced = null;

        foreach ($snapshot->correlations as $correlation) {
            $index = $this->indexOf($snapshot->process, $correlation);

            if (null === $index) {
                continue;
            }

            if ($snapshot->new || (null !== $replaced && $replaced !== $index)) {
                throw CorrelationConflict::of($snapshot, $correlation);
            }

            $replaced = $index;
        }

        $stored = serialize(new ProcessSnapshot($snapshot->process, $snapshot->correlations, $snapshot->state));

        if (null === $replaced) {
            $this->stored[] = $stored;

            return;
        }

        $this->stored[$replaced] = $stored;
    }

    public function remove(string $process, Correlation $correlation): void
    {
        $this->stored = array_values(array_filter(
            $this->stored,
            static fn (string $stored): bool => !self::identifies(self::unserialized($stored), $process, $correlation),
        ));
    }

    /**
     * @return list<ProcessSnapshot>
     */
    public function snapshots(): array
    {
        return array_values(array_map(self::unserialized(...), $this->stored));
    }

    private function indexOf(string $process, Correlation $correlation): ?int
    {
        foreach ($this->stored as $index => $stored) {
            if (self::identifies(self::unserialized($stored), $process, $correlation)) {
                return $index;
            }
        }

        return null;
    }

    private static function identifies(ProcessSnapshot $snapshot, string $process, Correlation $correlation): bool
    {
        return $snapshot->process === $process && $correlation->isAmong($snapshot->correlations);
    }

    private static function unserialized(string $stored): ProcessSnapshot
    {
        $snapshot = unserialize($stored);

        if ($snapshot instanceof ProcessSnapshot) {
            return $snapshot;
        }

        throw new LogicException('The store holds something other than a process snapshot.');
    }
}
