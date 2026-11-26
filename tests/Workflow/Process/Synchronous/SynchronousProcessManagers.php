<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Synchronous;

use Closure;
use DomainEngine\Library\Application\Command;
use DomainEngine\Library\Application\CommandBus;
use DomainEngine\Library\Application\IntegrationEvent;
use DomainEngine\Library\Application\IntegrationEventBus;
use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\ProcessDefinition;
use DomainEngine\Library\Workflow\Process\ProcessHandler;
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Process\ProcessStore;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Test double of a synchronous adapter — the smallest listener of a domain event bus that drives
 * process managers through their public contract only. A #[Persistent] process that has not ended
 * waits in the ProcessStore, and an event of a later request continues it.
 *
 * It proves that contract is sufficient and shows an application how to write its own adapter.
 * It is not part of the library.
 *
 * In a long-running worker (RoadRunner, FrankenPHP, Swoole) one instance serves request after request: it holds only
 * the processes of the event in flight, and reset() forgets them after a request that was aborted.
 * Look up: docs/process-managers/adapter.md#workers
 */
final class SynchronousProcessManagers implements ResetInterface
{
    /** @var list<ProcessManager> in memory while the event that brought them is being processed */
    private array $running = [];

    /** @var list<ProcessManager> whose released messages are being dispatched, innermost last */
    private array $dispatching = [];

    /**
     * @param array<class-string<ProcessManager>, Closure(): ProcessManager> $processes
     *        creates a new instance of each process; events reach the processes in this order
     */
    public function __construct(
        private readonly array $processes,
        private readonly CommandBus $commandBus,
        private readonly IntegrationEventBus $integrationEventBus,
        private readonly ProcessStore $store,
    ) {
    }

    /**
     * Forgets the processes of a request that ended without unwinding, e.g. killed by a timeout. A request that ends
     * normally or by an exception leaves nothing behind; the runtime's resetter calls this after every request.
     */
    public function reset(): void
    {
        $this->running = [];
        $this->dispatching = [];
    }

    public function on(DomainEvent $event): void
    {
        foreach ($this->processes as $class => $create) {
            $handler = ProcessDefinition::of($class)->handlerFor($event);

            if (null === $handler) {
                continue;
            }

            if ($handler->starts) {
                $this->start($create(), $event);
                continue;
            }

            $this->continue($class, $handler, $event);
        }
    }

    /**
     * Nothing reaches a process in memory once the event that started it has been processed:
     * a persistent process that has not ended waits in the store, any other must have ended.
     */
    private function start(ProcessManager $process, DomainEvent $event): void
    {
        $this->run($process, $event);

        if (ProcessDefinition::of($process::class)->persistent) {
            $this->keep($process, null);

            return;
        }

        $process->assertEnded();
    }

    /**
     * @param class-string<ProcessManager> $class
     */
    private function continue(string $class, ProcessHandler $step, DomainEvent $event): void
    {
        if (null === $step->correlatesBy) {
            $this->deliverToEach($this->causing($class), $event);

            return;
        }

        $correlation = $step->correlationOf($event);

        if (null === $correlation) {
            return;
        }

        $inMemory = $this->inMemoryCorrelatedWith($class, $correlation);

        if ([] !== $inMemory) {
            // One that has ended meanwhile receives nothing; its snapshot still in the store is stale.
            $this->deliverToEach($inMemory, $event);

            return;
        }

        $this->continueStored($class, $correlation, $event);
    }

    /**
     * @param class-string<ProcessManager> $class
     */
    private function continueStored(string $class, Correlation $correlation, DomainEvent $event): void
    {
        $snapshot = $this->store->find($class, $correlation);

        if (null === $snapshot) {
            return;
        }

        $process = ($this->processes[$class])();
        $process->restore($snapshot);
        $this->run($process, $event);
        $this->keep($process, $correlation);
    }

    /**
     * Stores a process that waits; forgets a stored process that has ended.
     */
    private function keep(ProcessManager $process, ?Correlation $storedBy): void
    {
        if (!$process->hasEnded()) {
            $this->store->save($process->snapshot());

            return;
        }

        if (null !== $storedBy) {
            $this->store->remove($process::class, $storedBy);
        }
    }

    /**
     * Keeps the process in memory while the event is processed, so the events its commands cause reach it.
     */
    private function run(ProcessManager $process, DomainEvent $event): void
    {
        $this->running[] = $process;

        try {
            $this->deliver($process, $event);
        } finally {
            $this->running = array_values(array_filter(
                $this->running,
                static fn (ProcessManager $running): bool => $running !== $process,
            ));
        }
    }

    /**
     * @param list<ProcessManager> $processes
     */
    private function deliverToEach(array $processes, DomainEvent $event): void
    {
        foreach ($processes as $process) {
            if ($process->hasEnded()) {
                continue;
            }

            $this->deliver($process, $event);
        }
    }

    /**
     * The processes in memory the correlation identifies, including one that has ended meanwhile.
     *
     * @param class-string<ProcessManager> $class
     * @return list<ProcessManager>
     */
    private function inMemoryCorrelatedWith(string $class, Correlation $correlation): array
    {
        return array_values(array_filter(
            $this->running,
            static fn (ProcessManager $running): bool => $running::class === $class
                && $running->isCorrelatedWith($correlation),
        ));
    }

    /**
     * The innermost process of the class whose released message caused the event being processed.
     *
     * @param class-string<ProcessManager> $class
     * @return list<ProcessManager>
     */
    private function causing(string $class): array
    {
        foreach (array_reverse($this->dispatching) as $process) {
            if ($process::class === $class) {
                return [$process];
            }
        }

        return [];
    }

    private function deliver(ProcessManager $process, DomainEvent $event): void
    {
        $process->handle($event);
        $this->dispatching[] = $process;

        try {
            foreach ($process->releaseMessages() as $message) {
                $this->dispatch($message);
            }
        } finally {
            array_pop($this->dispatching);
        }
    }

    private function dispatch(Command|IntegrationEvent $message): void
    {
        if ($message instanceof Command) {
            $this->commandBus->dispatch($message);

            return;
        }

        $this->integrationEventBus->dispatch($message);
    }
}
