<?php
declare(strict_types=1);

namespace DomainEngine\Library\Application;

use DomainEngine\Library\Domain\DomainEvent;

/**
 * Delivers domain events to whatever reacts to them inside the application, such as process managers.
 */
interface EventBus
{
    public function dispatch(DomainEvent ...$events): void;
}
