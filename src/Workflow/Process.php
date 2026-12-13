<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow;

use Attribute;

/**
 * Marks a process manager: a plain class whose #[Start] and #[Step] handlers react to domain events and return what
 * they decide — commands, integration events, or a Completion that completes the process.
 *
 * One object is one process instance; a ProcessInstance drives it through its lifecycle. The attribute goes on the
 * concrete class itself: PHP does not inherit attributes, and a parent class is a plain class its subclasses inherit
 * handlers and state from.
 *
 * Learn: docs/process-managers/tutorial.md · Look up: docs/process-managers/reference.md
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Process
{
}
