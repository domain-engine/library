<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Domain\DomainEvent;

/**
 * An event no fixture process handles.
 */
final readonly class CustomerRegistered implements DomainEvent
{
}
