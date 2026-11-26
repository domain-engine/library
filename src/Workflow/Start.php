<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow;

use Attribute;

/**
 * Marks the handler of the event that begins a process. The handler's single parameter type
 * is that event class.
 *
 * With $correlate, the process instance is correlated with the start event's public property
 * of that name, e.g. #[Start(correlate: 'orderId')].
 *
 * @see \DomainEngine\Library\Workflow\Process\ProcessManager
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Start
{
    public function __construct(
        public ?string $correlate = null,
    ) {
    }
}
