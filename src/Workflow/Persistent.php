<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow;

use Attribute;

/**
 * Marks a process manager whose instances may wait for an event of a later request, e.g. a payment
 * confirmed days later. Meanwhile the instance waits in a ProcessStore, found again by its correlation.
 * Its state — the properties that are not promoted, readonly or static — is stored and restored for it.
 *
 * Learn: docs/process-managers/tutorial.md (step 4) · Look up: docs/process-managers/reference.md
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Persistent
{
}
