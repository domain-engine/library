<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Application\Command;
use DomainEngine\Library\Application\IntegrationEvent;

/**
 * A message that is both a command and an integration event: a handler returning it would decide ambiguously.
 */
final readonly class ShipmentNotice implements Command, IntegrationEvent
{
    public function __construct(
        public string $orderId,
    ) {
    }
}
