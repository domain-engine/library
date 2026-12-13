<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow;

use DomainEngine\Library\Application\Command;
use DomainEngine\Library\Application\IntegrationEvent;

/**
 * What a handler returns to complete its process, with the last messages it decides, in order:
 *
 *     #[Step]
 *     public function onPaymentCharged(PaymentCharged $event): Completion
 *     {
 *         return new Completion(new ShipOrder($this->orderId));
 *     }
 *
 * A handler that completes only on some branches names it in a union, e.g. ReserveStock|Completion.
 * A process without #[Step] handlers completes after its start handler by itself.
 *
 * Look up: docs/process-managers/reference.md
 */
final readonly class Completion
{
    /** @var list<Command|IntegrationEvent> */
    public array $messages;

    public function __construct(Command|IntegrationEvent ...$messages)
    {
        $this->messages = array_values($messages);
    }
}
