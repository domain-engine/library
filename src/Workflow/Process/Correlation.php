<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process;

use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Domain\Value\IntValue;
use DomainEngine\Library\Domain\Value\StringValue;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use Stringable;

/**
 * "This process instance is about $property = $value", e.g. orderId = 42.
 *
 * The property is the name of the public property carrying the value on the events the process
 * reacts to. Values are identifiers compared as strings, so an OrderId value object and the int 42
 * correlate alike.
 */
final readonly class Correlation
{
    private function __construct(
        public string $property,
        public string $value,
    ) {
    }

    public static function of(string $property, mixed $value): self
    {
        $identifier = self::identifier($property, $value)
            ?? throw ProcessContractViolation::noCorrelationValue($property);

        return new self($property, $identifier);
    }

    /**
     * The correlation an event carries in its $property; null when the event carries no identifier
     * there (null, or an id object of an entity that is not stored yet): it belongs to no process instance.
     */
    public static function carriedBy(DomainEvent $event, string $property): ?self
    {
        return self::held($property, get_object_vars($event)[$property] ?? null);
    }

    /**
     * The correlation $value stands for under $property; null while it is no identifier yet (null or empty),
     * e.g. a process property that is set by a later handler.
     */
    public static function held(string $property, mixed $value): ?self
    {
        $identifier = self::identifier($property, $value);

        if (null === $identifier) {
            return null;
        }

        return new self($property, $identifier);
    }

    public function equals(self $other): bool
    {
        return $this->property === $other->property && $this->value === $other->value;
    }

    /**
     * @param list<self> $correlations
     */
    public function isAmong(array $correlations): bool
    {
        foreach ($correlations as $correlation) {
            if ($this->equals($correlation)) {
                return true;
            }
        }

        return false;
    }

    public function describe(): string
    {
        return $this->property . '=' . $this->value;
    }

    private static function identifier(string $property, mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }

        $identifier = self::text($property, $value);

        if ('' === $identifier) {
            return null;
        }

        return $identifier;
    }

    private static function text(string $property, mixed $value): string
    {
        if (is_int($value) || is_string($value)) {
            return (string) $value;
        }

        if ($value instanceof IntValue || $value instanceof StringValue) {
            return (string) $value->value;
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        throw ProcessContractViolation::unsupportedCorrelationValue($property, $value);
    }
}
