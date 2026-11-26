<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Synchronous;

use Closure;
use DomainEngine\Library\Application\Command;
use DomainEngine\Library\Application\CommandBus;
use DomainEngine\Library\Application\IntegrationEvent;
use DomainEngine\Library\Application\IntegrationEventBus;
use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Tests\Workflow\Process\Store\InMemoryProcessStore;
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Process\ProcessStore;

/**
 * A synchronous application in memory: command handlers are closures returning the domain events
 * they would record, and every recorded event is published to the process managers.
 * Commands without a handler record nothing. Every dispatched message is logged in order.
 * Each instance stands for one request, or for a long-running worker serving request after request.
 */
final class InMemoryApplication implements CommandBus, IntegrationEventBus
{
    private readonly SynchronousProcessManagers $processManagers;

    /** @var array<class-string<Command>, Closure(Command): list<DomainEvent>> */
    private array $commandHandlers = [];

    /** @var list<Command|IntegrationEvent> */
    private array $dispatched = [];

    /**
     * @param array<class-string<ProcessManager>, Closure(): ProcessManager> $processes
     * @param ProcessStore $store shared by applications that stand for successive requests
     */
    public function __construct(array $processes, ProcessStore $store = new InMemoryProcessStore())
    {
        $this->processManagers = new SynchronousProcessManagers($processes, $this, $this, $store);
    }

    /**
     * @template C of Command
     * @param class-string<C> $command
     * @param Closure(C): list<DomainEvent> $handler
     */
    public function handles(string $command, Closure $handler): self
    {
        /** @var Closure(Command): list<DomainEvent> $handler */
        $this->commandHandlers[$command] = $handler;

        return $this;
    }

    /**
     * What a long-running runtime does between two requests to the same worker.
     */
    public function reset(): void
    {
        $this->processManagers->reset();
    }

    public function happened(DomainEvent $event): void
    {
        $this->processManagers->on($event);
    }

    public function dispatch(Command|IntegrationEvent $message): void
    {
        $this->dispatched[] = $message;

        if (!$message instanceof Command) {
            return;
        }

        $handler = $this->commandHandlers[$message::class] ?? static fn (): array => [];

        foreach ($handler($message) as $event) {
            $this->happened($event);
        }
    }

    /**
     * @return list<Command|IntegrationEvent>
     */
    public function dispatched(): array
    {
        return $this->dispatched;
    }
}
