<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Domain\Value\Fixture;

use DomainEngine\Library\Domain\Value\StringValue;

final readonly class Sku extends StringValue
{
    public static function of(string $value): self
    {
        return new self($value);
    }
}
