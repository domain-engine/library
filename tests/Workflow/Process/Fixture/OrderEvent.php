<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Domain\DomainEvent;

/**
 * An abstract event: a handler cannot be typed with it, because events are matched by their exact class.
 */
abstract readonly class OrderEvent implements DomainEvent
{
}
