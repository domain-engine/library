<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process;

use DomainEngine\Library\Workflow\Process\Exception\CorrelationTaken;
use DomainEngine\Library\Workflow\Process\Exception\ProcessAlreadyStored;

/**
 * Port to where running #[Persistent] processes wait between events. Implemented by the application
 * (database table, document store, ...); used by the adapter that drives process managers. It runs in the caller's
 * transaction, and a correlation identifies at most one stored instance of a process class, also while events are
 * processed concurrently.
 *
 * Look up: docs/process-managers/adapter.md#store
 */
interface ProcessStore
{
    /**
     * Finds the stored instance and locks it until the caller's transaction ends.
     *
     * @param class-string<ProcessManager> $process
     */
    public function find(string $process, Correlation $correlation): ?ProcessSnapshot;

    /**
     * Stores the snapshot, replacing the stored instance it was restored from, and adds the correlations it
     * did not have yet; a process only ever gains correlations.
     *
     * @throws ProcessAlreadyStored when the snapshot is new and one of its correlations already identifies
     *                              a stored instance, also one stored concurrently
     * @throws CorrelationTaken     when the snapshot is not new and one of its correlations identifies
     *                              another stored instance
     */
    public function save(ProcessSnapshot $snapshot): void;

    /**
     * Forgets the stored instance, e.g. once it has ended.
     *
     * @param class-string<ProcessManager> $process
     */
    public function remove(string $process, Correlation $correlation): void;
}
