<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Domain\Value\Fixture;

use DomainEngine\Library\Domain\Value\IntValue;

final readonly class Quantity extends IntValue
{
    public static function of(int $value): self
    {
        return new self($value);
    }
}
