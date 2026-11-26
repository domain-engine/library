<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Domain\DomainEvent;

/**
 * An event whose order reference is untyped, as in a legacy event: it may carry a value that is not an identifier.
 */
final readonly class OrderAmended implements DomainEvent
{
    public function __construct(
        public mixed $orderId,
    ) {
    }
}
