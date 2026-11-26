<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Domain\DomainEvent;

/**
 * The bank was asked for a transfer; it will report under its own transfer number.
 */
final readonly class BankTransferRequested implements DomainEvent
{
    public function __construct(
        public string $orderId,
        public string $transferId,
    ) {
    }
}
