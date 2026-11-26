<?php
declare(strict_types=1);

namespace DomainEngine\Library\Domain\Value;

use DomainEngine\Library\Domain\Value;
use InvalidArgumentException;

/**
 * Two value objects of different types were put in order — an order number is neither more nor less
 * than a quantity.
 */
final class IncomparableValues extends InvalidArgumentException
{
    public static function of(Value $value, Value $other): self
    {
        return new self(sprintf('%s cannot be compared with %s.', $value::class, $other::class));
    }
}
