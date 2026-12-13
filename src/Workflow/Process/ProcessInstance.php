<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process;

use DomainEngine\Library\Application\Command;
use DomainEngine\Library\Application\IntegrationEvent;
use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use Generator;
use Throwable;

/**
 * “The process manager listens for messages indicating completion of work,
 * updates its state, and issues commands to other components to perform next steps.”
 *
 * One process instance: a #[Process] object, whose handlers decide by what they return, and the lifecycle this class
 * keeps around it. The instance only records the decisions: whoever drives it calls handle() and releaseMessages(),
 * like with an aggregate's recorded events. A #[Persistent] process waits between events as a snapshot() and
 * continues on a fresh object, restored().
 *
 * Learn: docs/process-managers/tutorial.md · Look up: docs/process-managers/reference.md
 */
final class ProcessInstance
{
    private ProcessStatus $status = ProcessStatus::NotStarted;

    /** The handler executing right now. */
    private ?ProcessHandler $handling = null;

    /** The handler that ran last, named in error messages. */
    private ?ProcessHandler $lastHandled = null;

    /** @var list<Command|IntegrationEvent> decided and not released yet */
    private array $messages = [];

    /** @var array<string, Correlation> by property */
    private array $correlations = [];

    /** Whether this instance was restored from a stored snapshot, so its snapshots are not new. */
    private bool $restored = false;

    private readonly ProcessDefinition $definition;

    private function __construct(
        public readonly object $process,
    ) {
        $this->definition = ProcessDefinition::of($process::class);
    }

    /**
     * A process that has not started yet; its object is new, created for this instance only.
     */
    public static function of(object $process): self
    {
        return new self($process);
    }

    /**
     * A stored process continuing on a new object: its correlations and state are those of the snapshot.
     */
    public static function restored(object $process, ProcessSnapshot $snapshot): self
    {
        if ($process::class !== $snapshot->process) {
            throw ProcessContractViolation::foreignSnapshot($process::class, $snapshot->process);
        }

        $instance = new self($process);

        foreach ($snapshot->correlations as $correlation) {
            $instance->remember($correlation);
        }

        $instance->definition->restoreState($process, $snapshot->state);
        $instance->status = ProcessStatus::Running;
        $instance->restored = true;

        return $instance;
    }

    /**
     * Delivers an event to the handler declared for its class and records what the handler returns.
     *
     * A handler is all-or-nothing: if it throws, its decisions are discarded, the exception propagates
     * and the instance refuses further events, because the state of its object may be half-changed.
     */
    public function handle(DomainEvent $event): void
    {
        $handler = $this->definition->handlerFor($event)
            ?? throw ProcessContractViolation::eventNotHandled($this->process::class, $event);
        $this->assertCanHandle($handler);
        // Read only once the process may handle the event: a completed process reports that it has completed,
        // whatever its correlated property holds.
        $carried = $handler->correlationOf($event);
        $this->assertBelongsHere($handler, $carried);

        $correlationsBefore = $this->correlations;

        if ($handler->starts) {
            $this->start($carried);
        }

        $this->handling = $handler;

        try {
            [$messages, $completes] = $this->decisionsOf($handler, $this->process->{$handler->method}($event));

            foreach ($this->definition->correlationsOf($this->process) as $correlation) {
                $this->remember($correlation);
            }
        } catch (Throwable $failure) {
            $this->status = ProcessStatus::Failed;
            $this->correlations = $correlationsBefore;

            throw $failure;
        } finally {
            $this->handling = null;
            $this->lastHandled = $handler;
        }

        array_push($this->messages, ...$messages);

        if ($completes || !$this->definition->hasSteps()) {
            $this->status = ProcessStatus::Completed;
        }
    }

    /**
     * Hands over the commands and integration events decided so far, in order, and forgets them.
     *
     * @return list<Command|IntegrationEvent>
     */
    public function releaseMessages(): array
    {
        $this->assertNotHandling(__FUNCTION__);
        $messages = $this->messages;
        $this->messages = [];

        return $messages;
    }

    public function hasCompleted(): bool
    {
        return ProcessStatus::Completed === $this->status;
    }

    /**
     * Whether this instance is the one the correlation identifies, also once it has completed: a driver finds it in
     * memory by it, then delivers only while it has not completed. A failed handler keeps no correlation it brought.
     */
    public function isCorrelatedWith(Correlation $correlation): bool
    {
        return isset($this->correlations[$correlation->property])
            && $this->correlations[$correlation->property]->equals($correlation);
    }

    /**
     * For drivers that know nothing can reach this instance any more, e.g. a synchronous adapter
     * once the event that started a non-persistent process has been processed.
     */
    public function assertCompleted(): void
    {
        if ($this->hasCompleted()) {
            return;
        }

        if (ProcessStatus::Failed === $this->status) {
            throw ProcessContractViolation::failedInsteadOfCompleting($this->process::class, $this->lastHandled);
        }

        throw ProcessContractViolation::notCompleted($this->process::class, $this->lastHandled, $this->definition->steps());
    }

    /**
     * The running #[Persistent] process as data, to wait in a ProcessStore until an event correlated
     * with it happens. Release its messages first.
     *
     * Taking a snapshot changes nothing, so it can be retried. A snapshot is new unless this instance was
     * restored from a stored one: to continue a process after saving it, restore it into a new instance.
     */
    public function snapshot(): ProcessSnapshot
    {
        $this->assertNotHandling(__FUNCTION__);

        if (!$this->definition->persistent) {
            throw ProcessContractViolation::notPersistent($this->process::class);
        }

        if (ProcessStatus::Failed === $this->status) {
            throw ProcessContractViolation::failedBeforeStoring($this->process::class, $this->lastHandled);
        }

        if (ProcessStatus::Running !== $this->status) {
            throw ProcessContractViolation::notRunning($this->process::class);
        }

        if ([] !== $this->messages) {
            throw ProcessContractViolation::unreleasedMessages($this->process::class);
        }

        if ([] === array_intersect(array_keys($this->correlations), $this->definition->correlatedStepProperties())) {
            throw ProcessContractViolation::unfindable($this->process::class, $this->definition->correlatedStepProperties());
        }

        return new ProcessSnapshot(
            $this->process::class,
            array_values($this->correlations),
            $this->definition->stateOf($this->process),
            !$this->restored,
        );
    }

    /**
     * What the handler decided: the messages it returned or yielded, in order, and whether it completes the process.
     *
     * @return array{list<Command|IntegrationEvent>, bool}
     */
    private function decisionsOf(ProcessHandler $handler, mixed $returned): array
    {
        if (null === $returned) {
            return [[], false];
        }

        if ($returned instanceof Completion) {
            return [$returned->messages, true];
        }

        if ($returned instanceof Command || $returned instanceof IntegrationEvent) {
            return [[$returned], false];
        }

        if ($handler->yields && $returned instanceof Generator) {
            return [$this->yieldedBy($handler, $returned), false];
        }

        throw ProcessContractViolation::unexpectedDecision($this->process::class, $handler, $returned);
    }

    /**
     * Runs a generator handler to its end: its body executes only while its messages are taken.
     *
     * @param Generator<mixed, mixed, mixed, mixed> $decisions
     * @return list<Command|IntegrationEvent>
     */
    private function yieldedBy(ProcessHandler $handler, Generator $decisions): array
    {
        $messages = [];

        foreach ($decisions as $decision) {
            if (!$decision instanceof Command && !$decision instanceof IntegrationEvent) {
                throw ProcessContractViolation::unexpectedDecision($this->process::class, $handler, $decision);
            }

            $messages[] = $decision;
        }

        if (null !== $decisions->getReturn()) {
            throw ProcessContractViolation::unexpectedDecision($this->process::class, $handler, $decisions->getReturn());
        }

        return $messages;
    }

    private function assertCanHandle(ProcessHandler $handler): void
    {
        if (null !== $this->handling) {
            throw ProcessContractViolation::reentered($this->process::class, $handler, $this->handling);
        }

        if (ProcessStatus::Failed === $this->status) {
            throw ProcessContractViolation::failed($this->process::class, $handler, $this->lastHandled);
        }

        if (ProcessStatus::Completed === $this->status) {
            throw ProcessContractViolation::completed($this->process::class, $handler);
        }

        if ($handler->starts && ProcessStatus::NotStarted !== $this->status) {
            throw ProcessContractViolation::alreadyStarted($this->process::class, $handler);
        }

        if (!$handler->starts && ProcessStatus::NotStarted === $this->status) {
            throw ProcessContractViolation::notStarted($this->process::class, $handler);
        }
    }

    private function assertBelongsHere(ProcessHandler $handler, ?Correlation $carried): void
    {
        if (null === $handler->correlatesBy) {
            return;
        }

        if (null === $carried) {
            throw ProcessContractViolation::carriesNoCorrelation($this->process::class, $handler);
        }

        if ($handler->starts) {
            return;
        }

        $own = $this->correlations[$carried->property]
            ?? throw ProcessContractViolation::notCorrelated($this->process::class, $handler, $carried);

        if (!$own->equals($carried)) {
            throw ProcessContractViolation::correlationMismatch($this->process::class, $handler, $carried, $own);
        }
    }

    private function start(?Correlation $carried): void
    {
        $this->status = ProcessStatus::Running;

        if (null !== $carried) {
            $this->remember($carried);
        }
    }

    private function remember(Correlation $correlation): void
    {
        $own = $this->correlations[$correlation->property] ?? null;

        if (null !== $own && !$own->equals($correlation)) {
            throw ProcessContractViolation::correlationChanged($this->process::class, $own, $correlation);
        }

        $this->correlations[$correlation->property] = $correlation;
    }

    private function assertNotHandling(string $method): void
    {
        if (null !== $this->handling) {
            throw ProcessContractViolation::calledWhileHandling($this->process::class, $method, $this->handling);
        }
    }
}
