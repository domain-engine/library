<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process\Exception;

use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Process;
use LogicException;
use ReflectionMethod;

/**
 * A process manager class does not follow the rules of a process definition.
 *
 * @see \DomainEngine\Library\Workflow\Process\ProcessDefinition
 */
final class InvalidProcessDefinition extends LogicException
{
    public static function notAProcess(string $class): self
    {
        return new self(sprintf(
            '%s cannot be used as a process: it must be a concrete class marked #[%s] itself '
            . '(PHP does not inherit attributes from a parent class).',
            $class,
            Process::class,
        ));
    }

    public static function withoutStart(string $class): self
    {
        return new self(sprintf(
            'Process %s has no #[Start] handler, so it can never begin. '
            . 'Mark the method reacting to the first event with #[Start].',
            $class,
        ));
    }

    public static function ambiguousMarker(ReflectionMethod $method): self
    {
        return new self(sprintf(
            'Handler %s is marked both #[Start] and #[Step]. A handler either begins the process or continues it.',
            self::name($method),
        ));
    }

    public static function handlerNotPublic(ReflectionMethod $method): self
    {
        return new self(sprintf(
            'Handler %s must be a public, non-static method.',
            self::name($method),
        ));
    }

    public static function handlerReturnType(ReflectionMethod $method): self
    {
        return new self(sprintf(
            'Handler %s must declare what it decides in its return type: void, or command and integration event '
            . 'classes, alone, nullable or in a union, with %s when it may complete the process. '
            . 'A handler deciding several messages yields them and returns iterable or Generator.',
            self::name($method),
            Completion::class,
        ));
    }

    public static function neverCompletes(string $class): self
    {
        return new self(sprintf(
            'Process %s has steps, but no handler can complete it: none names %s in its return type. '
            . 'Return a Completion from every handler that finishes the process, including early returns.',
            $class,
            Completion::class,
        ));
    }

    public static function correlatingPropertyNotState(string $class, string $property): self
    {
        return new self(sprintf(
            'Process %s correlates by "%s", so its property $%s correlates the process with its value, but it is '
            . 'promoted, readonly or static. Make it a plain property the handlers set, or rename it.',
            $class,
            $property,
            $property,
        ));
    }

    public static function overriddenWithoutMarker(ReflectionMethod $method, ReflectionMethod $marked): self
    {
        return new self(sprintf(
            'Handler %s is overridden by %s without its #[Start] / #[Step] attribute, and PHP does not inherit '
            . 'attributes, so the event would never reach it. Repeat the attribute on the override.',
            self::name($marked),
            self::name($method),
        ));
    }

    public static function handlerSignature(ReflectionMethod $method): self
    {
        return new self(sprintf(
            'Handler %s must take exactly one parameter typed with a concrete event class implementing %s.',
            self::name($method),
            DomainEvent::class,
        ));
    }

    public static function eventHandledTwice(string $class, string $eventClass, string $firstMethod, string $secondMethod): self
    {
        return new self(sprintf(
            'Process %s handles %s in both %s() and %s(). An event means one thing to a process: '
            . 'merge the handlers, or move an unrelated reaction into its own process.',
            $class,
            $eventClass,
            $firstMethod,
            $secondMethod,
        ));
    }

    public static function missingCorrelationProperty(ReflectionMethod $method, string $eventClass, string $property): self
    {
        return new self(sprintf(
            'Handler %s correlates by "%s", but %s has no public property of that name.',
            self::name($method),
            $property,
            $eventClass,
        ));
    }

    public static function persistentWithoutCorrelatedStep(string $class): self
    {
        return new self(sprintf(
            'Persistent process %s has no #[Step(correlate: ...)], so no event could find a stored instance again.',
            $class,
        ));
    }

    public static function stateWithoutDefault(string $class, string $property): self
    {
        return new self(sprintf(
            'State property $%s of persistent process %s needs a default value: its value when the process starts. '
            . 'If it is a dependency, promote it in the constructor or make it readonly.',
            $property,
            $class,
        ));
    }

    public static function stateDeclaredTwice(string $class, string $property): self
    {
        return new self(sprintf(
            'Persistent process %s declares state property $%s in two classes of its hierarchy. Rename one of them.',
            $class,
            $property,
        ));
    }

    private static function name(ReflectionMethod $method): string
    {
        return $method->class . '::' . $method->getName() . '()';
    }
}
