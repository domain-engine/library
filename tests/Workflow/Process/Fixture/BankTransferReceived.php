<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Domain\DomainEvent;

/**
 * A transfer may arrive without an order reference; then it belongs to no process.
 */
final readonly class BankTransferReceived implements DomainEvent
{
    public function __construct(
        public ?string $orderId,
    ) {
    }
}
