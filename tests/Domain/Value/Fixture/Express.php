<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Domain\Value\Fixture;

use DomainEngine\Library\Domain\Value\BoolValue;

final readonly class Express extends BoolValue
{
    public static function of(bool $value): self
    {
        return new self($value);
    }
}
