<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

/**
 * A value object with private properties: serialized, it contains NUL bytes.
 */
final readonly class DeliveryWindow
{
    public function __construct(
        private string $from,
        private string $until,
    ) {
    }

    public function describe(): string
    {
        return $this->from . '–' . $this->until;
    }
}
