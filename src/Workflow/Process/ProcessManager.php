<?php

declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process;

use DomainEngine\Library\Application\Command;
use DomainEngine\Library\Application\IntegrationEvent;
use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Domain\Value\IntValue;
use DomainEngine\Library\Domain\Value\StringValue;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use ReflectionMethod;
use Stringable;
use Throwable;

/**
 * “The process manager listens for messages indicating completion of work,
 * updates its state, and issues commands to other components to perform next steps.”
 *
 * One instance is one process instance. Handlers marked #[Start] / #[Step] decide with send(),
 * publish(), end() and correlate(). The process only records its decisions: whoever drives it calls
 * handle() and releaseMessages(), like with an aggregate's recorded events. A #[Persistent] process
 * waits between events as a snapshot() and continues on a fresh instance after restore().
 *
 * Learn: docs/process-managers/tutorial.md · Look up: docs/process-managers/reference.md
 */
abstract class ProcessManager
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

    /**
     * Decide to send a command; it is released after the handler.
     */
    final protected function send(Command $command): void
    {
        $this->record($command, __FUNCTION__);
    }

    /**
     * Decide to publish an integration event; it is released after the handler.
     */
    final protected function publish(IntegrationEvent $event): void
    {
        $this->record($event, __FUNCTION__);
    }

    /**
     * Finish the process. Decisions made so far, including in this handler, are kept.
     * A process without #[Step] handlers ends after its start handler by itself.
     */
    final protected function end(): void
    {
        $this->assertHandling(__FUNCTION__);
        $this->status = ProcessStatus::Ended;
    }

    /**
     * Correlate the process with a value learned while running, so that #[Step(correlate: $property)]
     * handlers accept events whose $property equals $value.
     */
    final protected function correlate(string $property, int|string|Stringable|IntValue|StringValue $value): void
    {
        $this->assertHandling(__FUNCTION__);
        $this->remember(Correlation::of($property, $value));
    }

    /**
     * Delivers an event to the handler declared for its class.
     *
     * A handler is all-or-nothing: if it throws, its decisions are discarded, the exception propagates
     * and the instance refuses further events, because its own state may be half-changed.
     */
    final public function handle(DomainEvent $event): void
    {
        $handler = $this->definition()->handlerFor($event)
            ?? throw ProcessContractViolation::eventNotHandled(static::class, $event);
        $this->assertCanHandle($handler);
        // Read only once the process may handle the event: an ended process reports that it has ended,
        // whatever its correlated property holds.
        $carried = $handler->correlationOf($event);
        $this->assertBelongsHere($handler, $carried);

        $messagesBefore = count($this->messages);
        $correlationsBefore = $this->correlations;

        if ($handler->starts) {
            $this->start($carried);
        }

        $this->handling = $handler;

        try {
            // Invoked through reflection of the concrete class: a plain $this->{$method}() call from this scope
            // would resolve a handler named like one of this class's private methods (start, record, ...) to it.
            (new ReflectionMethod(static::class, $handler->method))->invoke($this, $event);
        } catch (Throwable $failure) {
            $this->status = ProcessStatus::Failed;
            $this->messages = array_slice($this->messages, 0, $messagesBefore);
            $this->correlations = $correlationsBefore;

            throw $failure;
        } finally {
            $this->handling = null;
            $this->lastHandled = $handler;
        }

        if (!$this->definition()->hasSteps()) {
            $this->status = ProcessStatus::Ended;
        }
    }

    /**
     * Hands over the commands and integration events decided so far, in order, and forgets them.
     *
     * @return list<Command|IntegrationEvent>
     */
    final public function releaseMessages(): array
    {
        $this->assertNotHandling(__FUNCTION__);
        $messages = $this->messages;
        $this->messages = [];

        return $messages;
    }

    final public function hasEnded(): bool
    {
        return ProcessStatus::Ended === $this->status;
    }

    /**
     * Whether this instance is the one the correlation identifies, also once it has ended: a driver finds it in
     * memory by it, then delivers only while it has not ended. A failed handler or restore() keeps no correlation.
     */
    final public function isCorrelatedWith(Correlation $correlation): bool
    {
        return isset($this->correlations[$correlation->property])
            && $this->correlations[$correlation->property]->equals($correlation);
    }

    /**
     * For drivers that know nothing can reach this instance any more, e.g. a synchronous adapter
     * once the event that started a non-persistent process has been processed.
     */
    final public function assertEnded(): void
    {
        if ($this->hasEnded()) {
            return;
        }

        if (ProcessStatus::Failed === $this->status) {
            throw ProcessContractViolation::failedInsteadOfEnding(static::class, $this->lastHandled);
        }

        throw ProcessContractViolation::notEnded(static::class, $this->lastHandled, $this->definition()->steps());
    }

    /**
     * The running #[Persistent] process as data, to wait in a ProcessStore until an event correlated
     * with it happens. Release its messages first.
     *
     * Taking a snapshot changes nothing, so it can be retried. A snapshot is new unless this instance was
     * restored from a stored one: to continue a process after saving it, restore it into a new instance.
     */
    final public function snapshot(): ProcessSnapshot
    {
        $this->assertNotHandling(__FUNCTION__);
        $definition = $this->definition();

        if (!$definition->persistent) {
            throw ProcessContractViolation::notPersistent(static::class);
        }

        if (ProcessStatus::Failed === $this->status) {
            throw ProcessContractViolation::failedBeforeStoring(static::class, $this->lastHandled);
        }

        if (ProcessStatus::Running !== $this->status) {
            throw ProcessContractViolation::notRunning(static::class);
        }

        if ([] !== $this->messages) {
            throw ProcessContractViolation::unreleasedMessages(static::class);
        }

        if ([] === array_intersect(array_keys($this->correlations), $definition->correlatedStepProperties())) {
            throw ProcessContractViolation::unfindable(static::class, $definition->correlatedStepProperties());
        }

        return new ProcessSnapshot(
            static::class,
            array_values($this->correlations),
            $definition->stateOf($this),
            !$this->restored,
        );
    }

    /**
     * Continues a stored process on this new instance. If the snapshot cannot be restored, the exception
     * propagates and the instance refuses every event, like one whose handler failed.
     */
    final public function restore(ProcessSnapshot $snapshot): void
    {
        if (static::class !== $snapshot->process) {
            throw ProcessContractViolation::foreignSnapshot(static::class, $snapshot->process);
        }

        if (ProcessStatus::NotStarted !== $this->status) {
            throw ProcessContractViolation::restoredAfterStart(static::class);
        }

        try {
            foreach ($snapshot->correlations as $correlation) {
                $this->remember($correlation);
            }

            $this->definition()->restoreState($this, $snapshot->state);
        } catch (Throwable $failure) {
            $this->status = ProcessStatus::Failed;
            $this->correlations = [];

            throw $failure;
        }

        $this->status = ProcessStatus::Running;
        $this->restored = true;
    }

    private function definition(): ProcessDefinition
    {
        return ProcessDefinition::of(static::class);
    }

    private function assertCanHandle(ProcessHandler $handler): void
    {
        if (null !== $this->handling) {
            throw ProcessContractViolation::reentered(static::class, $handler, $this->handling);
        }

        if (ProcessStatus::Failed === $this->status) {
            throw ProcessContractViolation::failed(static::class, $handler, $this->lastHandled);
        }

        if (ProcessStatus::Ended === $this->status) {
            throw ProcessContractViolation::ended(static::class, $handler);
        }

        if ($handler->starts && ProcessStatus::NotStarted !== $this->status) {
            throw ProcessContractViolation::alreadyStarted(static::class, $handler);
        }

        if (!$handler->starts && ProcessStatus::NotStarted === $this->status) {
            throw ProcessContractViolation::notStarted(static::class, $handler);
        }
    }

    private function assertBelongsHere(ProcessHandler $handler, ?Correlation $carried): void
    {
        if (null === $handler->correlatesBy) {
            return;
        }

        if (null === $carried) {
            throw ProcessContractViolation::carriesNoCorrelation(static::class, $handler);
        }

        if ($handler->starts) {
            return;
        }

        $own = $this->correlations[$carried->property]
            ?? throw ProcessContractViolation::notCorrelated(static::class, $handler, $carried);

        if (!$own->equals($carried)) {
            throw ProcessContractViolation::correlationMismatch(static::class, $handler, $carried, $own);
        }
    }

    private function start(?Correlation $carried): void
    {
        $this->status = ProcessStatus::Running;

        if (null !== $carried) {
            $this->remember($carried);
        }
    }

    private function record(Command|IntegrationEvent $message, string $decision): void
    {
        $this->assertHandling($decision);
        $this->messages[] = $message;
    }

    private function remember(Correlation $correlation): void
    {
        $own = $this->correlations[$correlation->property] ?? null;

        if (null !== $own && !$own->equals($correlation)) {
            throw ProcessContractViolation::correlationChanged(static::class, $own, $correlation);
        }

        $this->correlations[$correlation->property] = $correlation;
    }

    private function assertNotHandling(string $method): void
    {
        if (null !== $this->handling) {
            throw ProcessContractViolation::calledWhileHandling(static::class, $method, $this->handling);
        }
    }

    private function assertHandling(string $decision): void
    {
        if (null === $this->handling) {
            throw ProcessContractViolation::outsideOfHandler(static::class, $decision);
        }
    }
}
