<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process;

/**
 * Lifecycle of a process manager instance: NotStarted → Running → Ended, or Failed when a handler throws.
 *
 * @internal state of ProcessManager
 */
enum ProcessStatus
{
    case NotStarted;
    case Running;
    case Ended;
    case Failed;
}
