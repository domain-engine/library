<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

/**
 * A service a process manager depends on.
 */
final class ShippingRules
{
    public function canShip(string $orderId): bool
    {
        return '' !== $orderId;
    }
}
