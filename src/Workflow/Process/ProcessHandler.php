<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process;

use DomainEngine\Library\Domain\DomainEvent;

/**
 * One #[Start] or #[Step] method of a process manager: the event class it handles, whether
 * the event begins the process, and the event property it correlates by (null when it does not).
 */
final readonly class ProcessHandler
{
    /**
     * @param class-string<DomainEvent> $eventClass
     */
    public function __construct(
        public string $method,
        public string $eventClass,
        public bool $starts,
        public ?string $correlatesBy,
    ) {
    }

    /**
     * The correlation the event carries for this handler; null when the handler does not correlate
     * or the event carries no identifier.
     */
    public function correlationOf(DomainEvent $event): ?Correlation
    {
        if (null === $this->correlatesBy) {
            return null;
        }

        return Correlation::carriedBy($event, $this->correlatesBy);
    }

    /**
     * Human-readable form used in messages, e.g. "onOrderPlaced(OrderPlaced)".
     */
    public function describe(): string
    {
        $eventClassSegments = explode('\\', $this->eventClass);

        return sprintf('%s(%s)', $this->method, end($eventClassSegments));
    }
}
