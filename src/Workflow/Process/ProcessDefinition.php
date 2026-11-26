<?php
declare(strict_types=1);

namespace DomainEngine\Library\Workflow\Process;

use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process\Exception\InvalidProcessDefinition;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * The specification a process manager declares with #[Start], #[Step] and #[Persistent], read and
 * validated once per class. ProcessManager uses it to enforce its lifecycle; adapters use it to
 * subscribe, route and store processes.
 *
 * Rules (each violation throws InvalidProcessDefinition):
 * - the class is a concrete ProcessManager with at least one #[Start];
 * - a handler is a non-private, non-static method with exactly one parameter,
 *   typed with a concrete class implementing DomainEvent;
 * - a method is either #[Start] or #[Step], and an event class is handled by one method only;
 * - a correlation property is a public, non-static property of the handler's event class;
 * - a #[Persistent] process (the attribute may be on a parent) has a correlated #[Step], so a stored
 *   instance can be found again, and each of its state properties has a default value.
 */
final class ProcessDefinition
{
    /** @var array<string, self> */
    private static array $definitions = [];

    /**
     * @param class-string<ProcessManager> $class
     * @param array<class-string<DomainEvent>, ProcessHandler> $handlers
     * @param array<string, ReflectionProperty> $state state properties of a persistent process, by name
     */
    private function __construct(
        public readonly string $class,
        public readonly bool $persistent,
        private readonly array $handlers,
        private readonly array $state,
    ) {
    }

    public static function of(string $class): self
    {
        return self::$definitions[$class] ??= self::read($class);
    }

    public function handlerFor(DomainEvent $event): ?ProcessHandler
    {
        return $this->handlers[$event::class] ?? null;
    }

    /**
     * @return list<ProcessHandler> in declaration order
     */
    public function handlers(): array
    {
        return array_values($this->handlers);
    }

    /**
     * @return list<ProcessHandler> in declaration order
     */
    public function steps(): array
    {
        return array_values(array_filter(
            $this->handlers,
            static fn (ProcessHandler $handler): bool => !$handler->starts,
        ));
    }

    /**
     * Properties the correlated steps correlate by; a stored process is found only through one of them.
     *
     * @return list<string>
     */
    public function correlatedStepProperties(): array
    {
        $properties = [];

        foreach ($this->steps() as $step) {
            if (null !== $step->correlatesBy) {
                $properties[$step->correlatesBy] = $step->correlatesBy;
            }
        }

        return array_values($properties);
    }

    /**
     * A process without steps cannot wait for anything: it ends after its start handler.
     */
    public function hasSteps(): bool
    {
        return [] !== $this->steps();
    }

    /**
     * @return array<string, mixed> the state properties of a persistent process, by name
     */
    public function stateOf(ProcessManager $process): array
    {
        return array_map(
            static fn (ReflectionProperty $property): mixed => $property->getValue($process),
            $this->state,
        );
    }

    /**
     * Sets the state properties present in $state; a property missing there keeps its default value.
     *
     * @param array<string, mixed> $state
     */
    public function restoreState(ProcessManager $process, array $state): void
    {
        foreach (array_intersect_key($this->state, $state) as $name => $property) {
            $property->setValue($process, $state[$name]);
        }
    }

    private static function read(string $class): self
    {
        $process = self::reflectProcess($class);
        $persistent = self::isPersistent($process);
        $state = [];

        if ($persistent) {
            $state = self::statePropertiesOf($process);
        }

        $definition = new self($process->getName(), $persistent, self::handlersOf($process), $state);

        if (!$definition->hasStart()) {
            throw InvalidProcessDefinition::withoutStart($class);
        }

        if ($persistent && [] === $definition->correlatedStepProperties()) {
            throw InvalidProcessDefinition::persistentWithoutCorrelatedStep($class);
        }

        return $definition;
    }

    private function hasStart(): bool
    {
        foreach ($this->handlers as $handler) {
            if ($handler->starts) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return ReflectionClass<ProcessManager>
     */
    private static function reflectProcess(string $class): ReflectionClass
    {
        if (!is_subclass_of($class, ProcessManager::class)) {
            throw InvalidProcessDefinition::notAProcessManager($class);
        }

        $process = new ReflectionClass($class);

        if ($process->isAbstract()) {
            throw InvalidProcessDefinition::notAProcessManager($class);
        }

        return $process;
    }

    /**
     * @param ReflectionClass<ProcessManager> $process
     * @return array<class-string<DomainEvent>, ProcessHandler>
     */
    private static function handlersOf(ReflectionClass $process): array
    {
        $handlers = [];

        foreach ($process->getMethods() as $method) {
            $handler = self::handlerOf($method);

            if (null === $handler) {
                self::assertNotOverridingHandler($method);
                continue;
            }

            $alreadyHandledBy = $handlers[$handler->eventClass] ?? null;

            if (null !== $alreadyHandledBy) {
                throw InvalidProcessDefinition::eventHandledTwice(
                    $process->getName(),
                    $handler->eventClass,
                    $alreadyHandledBy->method,
                    $handler->method,
                );
            }

            $handlers[$handler->eventClass] = $handler;
        }

        self::assertNoPrivateHandlerInParents($process);

        return $handlers;
    }

    /**
     * getMethods() leaves out the private methods of parent classes: a private handler declared
     * there would otherwise be silently ignored instead of rejected.
     *
     * @param ReflectionClass<ProcessManager> $process
     */
    private static function assertNoPrivateHandlerInParents(ReflectionClass $process): void
    {
        foreach (array_slice(self::hierarchyOf($process), 1) as $parent) {
            foreach ($parent->getMethods(ReflectionMethod::IS_PRIVATE) as $method) {
                if ($method->class === $parent->getName() && [] !== self::markersOf($method)) {
                    throw InvalidProcessDefinition::handlerNotCallable($method);
                }
            }
        }
    }

    /**
     * PHP does not inherit attributes: an unmarked override of a parent's handler would silently stop
     * handling its event.
     */
    private static function assertNotOverridingHandler(ReflectionMethod $method): void
    {
        if ($method->isPrivate() || $method->isStatic()) {
            return;
        }

        $parent = $method->getDeclaringClass()->getParentClass();

        while (false !== $parent && $parent->hasMethod($method->getName())) {
            $overridden = $parent->getMethod($method->getName());

            if ($overridden->isPrivate()) {
                return;
            }

            if ([] !== self::markersOf($overridden)) {
                throw InvalidProcessDefinition::overriddenWithoutMarker($method, $overridden);
            }

            $parent = $overridden->getDeclaringClass()->getParentClass();
        }
    }

    /**
     * @return list<ReflectionAttribute<Start|Step>>
     */
    private static function markersOf(ReflectionMethod $method): array
    {
        return [
            ...$method->getAttributes(Start::class),
            ...$method->getAttributes(Step::class),
        ];
    }

    private static function handlerOf(ReflectionMethod $method): ?ProcessHandler
    {
        $markers = self::markersOf($method);

        if ([] === $markers) {
            return null;
        }

        if (count($markers) > 1) {
            throw InvalidProcessDefinition::ambiguousMarker($method);
        }

        if ($method->isPrivate() || $method->isStatic()) {
            throw InvalidProcessDefinition::handlerNotCallable($method);
        }

        $marker = $markers[0]->newInstance();
        $eventClass = self::eventClassOf($method);

        if (null !== $marker->correlate) {
            self::assertCorrelationProperty($method, $eventClass, $marker->correlate);
        }

        return new ProcessHandler($method->getName(), $eventClass, $marker instanceof Start, $marker->correlate);
    }

    /**
     * @return class-string<DomainEvent>
     */
    private static function eventClassOf(ReflectionMethod $method): string
    {
        $parameters = $method->getParameters();

        if (1 !== count($parameters)) {
            throw InvalidProcessDefinition::handlerSignature($method);
        }

        $type = $parameters[0]->getType();

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            throw InvalidProcessDefinition::handlerSignature($method);
        }

        $eventClass = $type->getName();

        if (!is_subclass_of($eventClass, DomainEvent::class)) {
            throw InvalidProcessDefinition::handlerSignature($method);
        }

        $event = new ReflectionClass($eventClass);

        if ($event->isInterface() || $event->isAbstract()) {
            throw InvalidProcessDefinition::handlerSignature($method);
        }

        return $event->getName();
    }

    /**
     * @param class-string<DomainEvent> $eventClass
     */
    private static function assertCorrelationProperty(ReflectionMethod $method, string $eventClass, string $property): void
    {
        $event = new ReflectionClass($eventClass);

        if (!$event->hasProperty($property)) {
            throw InvalidProcessDefinition::missingCorrelationProperty($method, $eventClass, $property);
        }

        $correlationProperty = $event->getProperty($property);

        if ($correlationProperty->isPublic() && !$correlationProperty->isStatic()) {
            return;
        }

        throw InvalidProcessDefinition::missingCorrelationProperty($method, $eventClass, $property);
    }

    /**
     * #[Persistent] on the class or on one of its parents.
     *
     * @param ReflectionClass<ProcessManager> $process
     */
    private static function isPersistent(ReflectionClass $process): bool
    {
        foreach (self::hierarchyOf($process) as $class) {
            if ([] !== $class->getAttributes(Persistent::class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The process class and its parents below ProcessManager, the classes a process definition is read from.
     *
     * @param ReflectionClass<ProcessManager> $process
     * @return non-empty-list<ReflectionClass<object>> the process class first
     */
    private static function hierarchyOf(ReflectionClass $process): array
    {
        $hierarchy = [$process];
        $parent = $process->getParentClass();

        while (false !== $parent && ProcessManager::class !== $parent->getName()) {
            $hierarchy[] = $parent;
            $parent = $parent->getParentClass();
        }

        return $hierarchy;
    }

    /**
     * State properties declared by the process class and its parents below ProcessManager.
     *
     * @param ReflectionClass<ProcessManager> $process
     * @return array<string, ReflectionProperty>
     */
    private static function statePropertiesOf(ReflectionClass $process): array
    {
        $state = [];

        foreach (self::hierarchyOf($process) as $class) {
            foreach ($class->getProperties() as $property) {
                if (!self::holdsState($property, $class)) {
                    continue;
                }

                $redeclared = $state[$property->getName()] ?? null;

                if (null !== $redeclared) {
                    // A subclass redeclaring a protected or public property (e.g. to change its default)
                    // still has one property; only a private one in a parent is a second, separate slot.
                    if (!$property->isPrivate() && !$redeclared->isPrivate()) {
                        continue;
                    }

                    throw InvalidProcessDefinition::stateDeclaredTwice($process->getName(), $property->getName());
                }

                if (!$property->hasDefaultValue()) {
                    throw InvalidProcessDefinition::stateWithoutDefault($process->getName(), $property->getName());
                }

                $state[$property->getName()] = $property;
            }
        }

        return $state;
    }

    /**
     * @param ReflectionClass<object> $declaringClass
     */
    private static function holdsState(ReflectionProperty $property, ReflectionClass $declaringClass): bool
    {
        return $property->class === $declaringClass->getName()
            && !$property->isStatic()
            && !$property->isPromoted()
            && !$property->isReadOnly();
    }
}
