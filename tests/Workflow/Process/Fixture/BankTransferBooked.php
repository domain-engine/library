<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Domain\DomainEvent;

final readonly class BankTransferBooked implements DomainEvent
{
    public function __construct(
        public string $transferId,
    ) {
    }
}
