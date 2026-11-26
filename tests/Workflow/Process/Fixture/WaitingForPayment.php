<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process\ProcessManager;

/**
 * A persistent parent: every process extending it is persistent too.
 */
#[Persistent]
abstract class WaitingForPayment extends ProcessManager
{
}
