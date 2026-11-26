<?php
declare(strict_types=1);

namespace DomainEngine\Library\Domain\Value;

use DomainEngine\Library\Domain\Value;

/**
 * Ordering (gt, lt, gte, lte) is byte-wise, like strcmp(): "10" < "9", also for numeric-looking strings.
 */
abstract readonly class StringValue implements Value
{
    protected function __construct(
        public string $value,
    ) {
    }

    public function eq(StringValue $other): bool
    {
        return $this->value === $other->value && $this::class === $other::class;
    }

    public function neq(StringValue $other): bool
    {
        return !$this->eq($other);
    }

    public function gt(StringValue $other): bool
    {
        $this->assertComparableWith($other);

        return strcmp($this->value, $other->value) > 0;
    }

    public function lt(StringValue $other): bool
    {
        $this->assertComparableWith($other);

        return strcmp($this->value, $other->value) < 0;
    }

    public function gte(StringValue $other): bool
    {
        $this->assertComparableWith($other);

        return strcmp($this->value, $other->value) >= 0;
    }

    public function lte(StringValue $other): bool
    {
        $this->assertComparableWith($other);

        return strcmp($this->value, $other->value) <= 0;
    }

    public function isEmpty(): bool
    {
        return $this->value === '';
    }

    public function contains(string $needle): bool
    {
        return str_contains($this->value, $needle);
    }

    public function startsWith(string $prefix): bool
    {
        return str_starts_with($this->value, $prefix);
    }

    public function endsWith(string $suffix): bool
    {
        return str_ends_with($this->value, $suffix);
    }

    /**
     * Ordering is defined between values of the same type only.
     */
    private function assertComparableWith(StringValue $other): void
    {
        if ($this::class !== $other::class) {
            throw IncomparableValues::of($this, $other);
        }
    }
}
