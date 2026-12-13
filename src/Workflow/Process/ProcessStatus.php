<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process;

/**
 * Lifecycle of a process instance: NotStarted → Running → Completed, or Failed when a handler throws.
 *
 * @internal state of ProcessInstance
 */
enum ProcessStatus
{
    case NotStarted;
    case Running;
    case Completed;
    case Failed;
}
