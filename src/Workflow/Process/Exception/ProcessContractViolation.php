<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process\Exception;

use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\ProcessHandler;
use LogicException;

/**
 * A process manager was used against its contract: an event delivered in a state that cannot
 * accept it, a decision made outside of a handler, a correlation that does not hold, or a process
 * stored or restored in a state it cannot be continued from.
 *
 * @see \DomainEngine\Library\Workflow\Process\ProcessManager
 */
final class ProcessContractViolation extends LogicException
{
    public static function eventNotHandled(string $process, DomainEvent $event): self
    {
        return new self(sprintf('Process %s has no handler for %s.', $process, $event::class));
    }

    public static function alreadyStarted(string $process, ProcessHandler $handler): self
    {
        return new self(sprintf(
            'Process %s has already started and cannot start again with %s. Every start needs a new instance.',
            $process,
            $handler->describe(),
        ));
    }

    public static function notStarted(string $process, ProcessHandler $handler): self
    {
        return new self(sprintf(
            'Process %s has not started, so it cannot continue with %s.',
            $process,
            $handler->describe(),
        ));
    }

    public static function ended(string $process, ProcessHandler $handler): self
    {
        return new self(sprintf('Process %s has ended and cannot handle %s.', $process, $handler->describe()));
    }

    public static function failed(string $process, ProcessHandler $handler, ?ProcessHandler $failedIn): self
    {
        return new self(sprintf(
            'Process %s failed in %s and cannot handle %s. Discard this instance.',
            $process,
            self::failedIn($failedIn),
            $handler->describe(),
        ));
    }

    public static function reentered(string $process, ProcessHandler $handler, ProcessHandler $handling): self
    {
        return new self(sprintf(
            'Process %s received %s while still executing %s. A handler must not dispatch commands or events '
            . 'itself; record them with send() / publish() and let them be released after the handler.',
            $process,
            $handler->describe(),
            $handling->describe(),
        ));
    }

    public static function outsideOfHandler(string $process, string $method): self
    {
        return new self(sprintf(
            '%s::%s() can only be called while a #[Start] or #[Step] handler is executing.',
            $process,
            $method,
        ));
    }

    public static function carriesNoCorrelation(string $process, ProcessHandler $handler): self
    {
        return new self(sprintf(
            'Process %s correlates %s by "%s", but the event carries no value there, so it belongs to no process instance.',
            $process,
            $handler->describe(),
            $handler->correlatesBy,
        ));
    }

    public static function notCorrelated(string $process, ProcessHandler $handler, Correlation $carried): self
    {
        return new self(sprintf(
            'Process %s continues with %s by "%s", but it was never correlated by "%s". '
            . 'Correlate it on start (#[Start(correlate: ...)]) or with correlate().',
            $process,
            $handler->describe(),
            $carried->property,
            $carried->property,
        ));
    }

    public static function correlationMismatch(string $process, ProcessHandler $handler, Correlation $carried, Correlation $own): self
    {
        return new self(sprintf(
            'Process %s is correlated with %s; %s carrying %s does not belong to it.',
            $process,
            $own->describe(),
            $handler->describe(),
            $carried->describe(),
        ));
    }

    public static function correlationChanged(string $process, Correlation $own, Correlation $new): self
    {
        return new self(sprintf(
            'Process %s is correlated with %s and cannot be re-correlated with %s.',
            $process,
            $own->describe(),
            $new->describe(),
        ));
    }

    public static function noCorrelationValue(string $property): self
    {
        return new self(sprintf('Cannot correlate by "%s" without a value.', $property));
    }

    public static function unsupportedCorrelationValue(string $property, mixed $value): self
    {
        return new self(sprintf(
            'Cannot correlate by "%s": %s is not an identifier. '
            . 'Use an int, a string, an IntValue / StringValue or a Stringable value object.',
            $property,
            get_debug_type($value),
        ));
    }

    /**
     * @param list<ProcessHandler> $steps
     */
    public static function notEnded(string $process, ?ProcessHandler $lastHandled, array $steps): self
    {
        return new self(sprintf(
            "Process %s has not ended; last handled: %s.\nSteps it can still take: %s.\n"
            . 'Call end() on every branch that finishes the process, including early returns, '
            . 'or mark the process #[Persistent] if it waits for a later event.',
            $process,
            self::describe($lastHandled),
            implode(', ', array_map(static fn (ProcessHandler $step): string => $step->describe(), $steps)),
        ));
    }

    public static function failedInsteadOfEnding(string $process, ?ProcessHandler $failedIn): self
    {
        return new self(sprintf(
            'Process %s has not ended because it failed in %s; see the exception that was thrown there. '
            . 'Discard this instance.',
            $process,
            self::failedIn($failedIn),
        ));
    }

    public static function notPersistent(string $process): self
    {
        return new self(sprintf('Process %s is not #[Persistent], so it cannot be stored.', $process));
    }

    public static function notRunning(string $process): self
    {
        return new self(sprintf(
            'Process %s is not running, so there is nothing to store: an ended process is removed from the store.',
            $process,
        ));
    }

    public static function failedBeforeStoring(string $process, ?ProcessHandler $failedIn): self
    {
        return new self(sprintf(
            'Process %s failed in %s, so it cannot be stored: its state may be half-changed. Discard this instance; '
            . 'a snapshot stored before is still valid.',
            $process,
            self::failedIn($failedIn),
        ));
    }

    public static function unreleasedMessages(string $process): self
    {
        return new self(sprintf(
            'Process %s has unreleased messages; release and dispatch them before storing the process, '
            . 'or they are lost.',
            $process,
        ));
    }

    /**
     * @param list<string> $stepProperties
     */
    public static function unfindable(string $process, array $stepProperties): self
    {
        return new self(sprintf(
            'Process %s is not correlated by %s, the property its correlated steps use, so no event could find it '
            . 'once stored. Correlate it on start (#[Start(correlate: ...)]) or with correlate().',
            $process,
            implode(' or ', array_map(static fn (string $property): string => '"' . $property . '"', $stepProperties)),
        ));
    }

    public static function calledWhileHandling(string $process, string $method, ProcessHandler $handling): self
    {
        return new self(sprintf(
            '%s::%s() cannot be called while %s is executing: a handler\'s decisions leave only after it has finished.',
            $process,
            $method,
            $handling->describe(),
        ));
    }

    public static function foreignSnapshot(string $process, string $snapshotProcess): self
    {
        return new self(sprintf('Process %s cannot be restored from a snapshot of %s.', $process, $snapshotProcess));
    }

    public static function restoredAfterStart(string $process): self
    {
        return new self(sprintf(
            'Process %s has already started; a snapshot is restored into a new instance.',
            $process,
        ));
    }

    /**
     * Only a failed restore() leaves a process failed without a handler that ran.
     */
    private static function failedIn(?ProcessHandler $handler): string
    {
        return $handler?->describe() ?? 'restore()';
    }

    private static function describe(?ProcessHandler $handler): string
    {
        return $handler?->describe() ?? 'none';
    }
}
