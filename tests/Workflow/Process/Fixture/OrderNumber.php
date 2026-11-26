<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process\Fixture;

use DomainEngine\Library\Domain\Value\IntValue;

final readonly class OrderNumber extends IntValue
{
    public static function of(int $value): self
    {
        return new self($value);
    }
}
