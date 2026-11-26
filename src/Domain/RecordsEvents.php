<?php
declare(strict_types=1);

namespace DomainEngine\Library\Domain;

/**
 * Lets an aggregate record what happened and hand it over later:
 *
 *     final class Stock implements AggregateRoot
 *     {
 *         use RecordsEvents;
 *
 *         public function reserve(string $orderId, int $quantity): void
 *         {
 *             // ...check the business rule, change the state...
 *             $this->recordThat(new StockReserved($orderId));
 *         }
 *     }
 *
 * The command handler saves the aggregate, then dispatches releaseEvents() through an EventBus.
 */
trait RecordsEvents
{
    /** @var list<DomainEvent> */
    private array $recordedEvents = [];

    protected function recordThat(DomainEvent $event): void
    {
        $this->recordedEvents[] = $event;
    }

    /**
     * Hands over the events recorded so far, in order, and forgets them.
     *
     * @return list<DomainEvent>
     */
    public function releaseEvents(): array
    {
        $events = $this->recordedEvents;
        $this->recordedEvents = [];

        return $events;
    }
}
