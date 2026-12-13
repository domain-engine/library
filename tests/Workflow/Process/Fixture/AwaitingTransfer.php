<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

/**
 * A parent class keeping the transfer number its subclasses correlate by, in a property of its own.
 */
abstract class AwaitingTransfer
{
    private ?string $transferId = null; // @phpstan-ignore property.onlyWritten (read as the process's correlation)

    protected function awaitTransfer(string $transferId): void
    {
        $this->transferId = $transferId;
    }
}
