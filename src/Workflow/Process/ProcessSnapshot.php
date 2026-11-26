<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process;

/**
 * Everything a running #[Persistent] process needs to continue on a fresh instance: its class,
 * the correlations events find it by, and its state by property name. Plain data for a ProcessStore.
 *
 * A new snapshot is of a process that has never been stored; one read back from a store is not new.
 *
 * Look up: docs/process-managers/reference.md (rule 19)
 */
final readonly class ProcessSnapshot
{
    /**
     * @param class-string<ProcessManager> $process
     * @param list<Correlation> $correlations
     * @param array<string, mixed> $state
     */
    public function __construct(
        public string $process,
        public array $correlations,
        public array $state,
        public bool $new = false,
    ) {
    }
}
