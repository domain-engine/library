<?php
declare(strict_types=1);

namespace DomainEngine\Library\Domain\Value;

use DomainEngine\Library\Domain\Value;

abstract readonly class IntValue implements Value
{
    // for consistency reasons value object is always created using static factory methods
    protected function __construct(
        public int $value,
    ) {
    }

    public function eq(IntValue $other): bool
    {
        return $this->value === $other->value && $this::class === $other::class;
    }

    public function neq(IntValue $other): bool
    {
        return !$this->eq($other);
    }

    public function gt(IntValue $other): bool
    {
        $this->assertComparableWith($other);

        return $this->value > $other->value;
    }

    public function lt(IntValue $other): bool
    {
        $this->assertComparableWith($other);

        return $this->value < $other->value;
    }

    public function gte(IntValue $other): bool
    {
        $this->assertComparableWith($other);

        return $this->value >= $other->value;
    }

    public function lte(IntValue $other): bool
    {
        $this->assertComparableWith($other);

        return $this->value <= $other->value;
    }

    /**
     * Ordering is defined between values of the same type only.
     */
    private function assertComparableWith(IntValue $other): void
    {
        if ($this::class !== $other::class) {
            throw IncomparableValues::of($this, $other);
        }
    }
}
