# Reference

Namespaces: attributes in `DomainEngine\Library\Workflow`, everything else in `DomainEngine\Library\Workflow\Process`.

- [Attributes](#attributes)
- [Methods for handlers](#handler-methods)
- [Methods for applications and tests](#driving-methods)
- [Rules](#rules)
- [Supporting types](#types)
- [Exceptions](#exceptions)

<a id="attributes"></a>
## Attributes

| Attribute | On | Meaning |
|---|---|---|
| `#[Start]` | method | Reacts to the event in its parameter type by beginning a new process. |
| `#[Start(correlate: 'p')]` | method | …and correlates the process with the event's property `p`. |
| `#[Step]` | method | Continues a running process with the event its own command caused. |
| `#[Step(correlate: 'p')]` | method | Continues the running process correlated with the event's property `p`. |
| `#[Persistent]` | class | The process may wait for an event of a later request; it is stored in between. Subclasses inherit it. |

<a id="handler-methods"></a>
## Methods for handlers

Protected, `final`; callable only while a `#[Start]` or `#[Step]` handler is executing.

| Method | Effect |
|---|---|
| `send(Command $command)` | Records a command. |
| `publish(IntegrationEvent $event)` | Records an integration event. |
| `end()` | Finishes the process. Decisions recorded so far are kept. |
| `correlate(string $property, int\|string\|Stringable\|IntValue\|StringValue $value)` | Correlates the process with a value learned while running. |

<a id="driving-methods"></a>
## Methods for applications and tests

Public, `final`. `releaseMessages()` and `snapshot()` are refused while a handler of the same object executes.

| Method | Effect |
|---|---|
| `handle(DomainEvent $event)` | Delivers the event to the handler declared for its class. |
| `releaseMessages(): list<Command\|IntegrationEvent>` | Returns the recorded commands and integration events in the order decided, and forgets them. |
| `hasEnded(): bool` | Whether the process has finished. |
| `isCorrelatedWith(Correlation $correlation): bool` | Whether the correlation identifies this process, also after it has ended. A failed handler or `restore()` leaves none. |
| `assertEnded()` | Throws, naming the last handler and the remaining steps, unless the process has ended. A failed process says where it failed instead. |
| `snapshot(): ProcessSnapshot` | The running persistent process as data, for a `ProcessStore`. Changes nothing, so it can be retried. `new` unless the object was restored. |
| `restore(ProcessSnapshot $snapshot)` | Continues a stored process on this new object. If it throws, the object refuses every event. |

<a id="rules"></a>
## Rules

**Definition** — checked once per class (`ProcessDefinition::of()`, or the first `handle()`); a violation throws
`InvalidProcessDefinition`:

1. The class is a concrete subclass of `ProcessManager` with at least one `#[Start]`.
2. A handler is a `protected` or `public`, non-static method with exactly one parameter, typed with a concrete class
   implementing `DomainEvent`.
3. A method is either `#[Start]` or `#[Step]`, and each event class is handled by one method only. An override of a
   handler repeats its attribute: PHP does not inherit attributes.
4. A `correlate` property is a public, non-static property of the handler's event class.
5. A `#[Persistent]` process has at least one `#[Step(correlate: ...)]`.
6. Every state property of a `#[Persistent]` process has a default value, and its name is unique in the class
   hierarchy. A subclass may redeclare an inherited protected or public state property, e.g. to change its default.

**Lifecycle** — a violation throws `ProcessContractViolation`:

7. A start handler runs on a new object only; a step only after the start; nothing after the end or after a failure.
8. An event is matched by its exact class: an event without a handler — including a subclass of a handler's
   parameter type — is refused.
9. While a handler executes, no event can reach the same object, and its `releaseMessages()` and `snapshot()` are
   refused.
10. A handler is all-or-nothing: if it throws, its commands, integration events, `end()` and correlations are
    discarded, and the object refuses further events.
11. A process without `#[Step]` handlers ends after its start handler.

**Correlation:**

12. A correlated handler refuses an event that carries no value in the property (`null`, `''`, or a `Stringable`
    that renders `''`).
13. A correlated step refuses an event whose value differs from the process's correlation, or when the process was
    never correlated by that property.
14. A correlation keeps its value once set.
15. Values may be `int`, `string`, `IntValue`, `StringValue` or `Stringable`, and are compared as strings.

**Persistence:**

16. The state of a persistent process is every property declared below `ProcessManager` that is neither promoted by
    the constructor, `readonly` nor `static` — including private properties of parent classes. A dependency assigned
    in the constructor body is state unless it is `readonly`.
17. Only a running `#[Persistent]` process whose messages have been released, and which is correlated by a property
    one of its correlated steps uses, can be snapshotted.
18. A snapshot is restored into a new object of the same class. Stored values for properties the class no longer has
    are ignored; properties missing from the snapshot keep their default.
19. A snapshot is `new` unless its object was restored from a stored snapshot. To continue a process after saving it,
    restore it into a new object. What a store refuses is part of [its contract](adapter.md#store).

<a id="types"></a>
## Supporting types

| Type | Purpose |
|---|---|
| `ProcessDefinition` | The specification of a class: `of($class)`, `handlers()`, `handlerFor($event)`, `steps()`, `hasSteps()`, `persistent`, `stateOf()`, `restoreState()`. |
| `ProcessHandler` | One handler: `method`, `eventClass`, `starts`, `correlatesBy`, `correlationOf($event)`. |
| `Correlation` | `property` and `value`: `of($property, $value)`, `carriedBy($event, $property)`, `equals()`, `isAmong($correlations)`. |
| `ProcessSnapshot` | `process` (class), `correlations`, `state` (by property name), `new`. |
| `ProcessStore` | Port to keep waiting processes: `find($process, $correlation)`, `save($snapshot)`, `remove($process, $correlation)`. See [driving process managers](adapter.md#store). |

<a id="exceptions"></a>
## Exceptions

Each message says what happened and what to change.

| Exception | Extends | Thrown when |
|---|---|---|
| `Exception\InvalidProcessDefinition` | `LogicException` | A definition rule (1–6) is broken. |
| `Exception\ProcessContractViolation` | `LogicException` | A lifecycle, correlation or persistence rule (7–18) is broken, or `assertEnded()` finds the process running. |
| `Exception\CorrelationConflict` | `RuntimeException` | Abstract: a `ProcessStore` refuses a snapshot whose correlation identifies another stored process. `of($snapshot, $correlation)` picks the subclass. |
| `Exception\ProcessAlreadyStored` | `CorrelationConflict` | …and the snapshot is new — usually a start event delivered twice. |
| `Exception\CorrelationTaken` | `CorrelationConflict` | …and the snapshot is of a continued process. |

For causes and fixes by symptom, see [troubleshooting](how-to.md#troubleshooting).
