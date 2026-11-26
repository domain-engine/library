<?php
declare(strict_types=1);

namespace DomainEngine\Library\Application;

/**
 * Hands an integration event over to the transport that delivers it outside of
 * this slice / bounded context (message broker, webhook, outbox relay, ...).
 *
 * Implementations decide whether delivery happens immediately or after the
 * surrounding transaction commits.
 */
interface IntegrationEventBus
{
    public function dispatch(IntegrationEvent $event): void;
}
