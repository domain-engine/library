<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Step;

/**
 * A parent class declaring a private handler, which no subclass could have called: an invalid definition.
 */
abstract class PayingPrivately extends ProcessManager
{
    #[Step] // @phpstan-ignore method.unused (the private handler is the invalid definition under test)
    private function onBankTransferReceived(BankTransferReceived $event): void
    {
    }
}
