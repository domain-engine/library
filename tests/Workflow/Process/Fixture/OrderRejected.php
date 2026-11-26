<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Application\IntegrationEvent;

final readonly class OrderRejected implements IntegrationEvent
{
    public function __construct(
        public string $orderId,
    ) {
    }
}
