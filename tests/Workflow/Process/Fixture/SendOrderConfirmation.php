<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Application\Command;

final readonly class SendOrderConfirmation implements Command
{
    public function __construct(
        public string $orderId,
    ) {
    }
}
