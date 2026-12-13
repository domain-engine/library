<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow;

use Attribute;

/**
 * Marks the handler of an event that continues a running process. The handler's single parameter
 * type is that event class.
 *
 * Without $correlate, the event belongs to the process instance whose command caused it.
 * With $correlate, the event belongs to the instance correlated with the event's public property
 * of that name, e.g. #[Step(correlate: 'orderId')]; any other instance refuses it. A process learns such a
 * correlation on start, or while running, from its own property of that name, e.g. private ?string $orderId.
 *
 * @see \DomainEngine\Library\Workflow\Process
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Step
{
    public function __construct(
        public ?string $correlate = null,
    ) {
    }
}
