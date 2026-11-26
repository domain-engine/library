<?php
declare(strict_types=1);

namespace DomainEngine\Library\Domain;

/**
 * An object with an identity that guards its business rules and records what happened.
 * Implement releaseEvents() with the RecordsEvents trait.
 */
interface AggregateRoot
{
    /**
     * @return list<DomainEvent> the events recorded since the last release, in order
     */
    public function releaseEvents(): array;
}
