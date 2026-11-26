<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Domain\Value\Fixture;

use DomainEngine\Library\Domain\Value\BoolValue;

final readonly class GiftWrapped extends BoolValue
{
    public static function of(bool $value): self
    {
        return new self($value);
    }
}
