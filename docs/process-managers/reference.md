# Reference

Namespaces: what a process manager uses — the attributes and `Completion` — in `DomainEngine\Library\Workflow`;
everything else in `DomainEngine\Library\Workflow\Process`.

- [Attributes](#attributes)
- [What a handler returns](#decisions)
- [Methods for applications and tests](#driving-methods)
- [Rules](#rules)
- [Supporting types](#types)
- [Exceptions](#exceptions)

<a id="attributes"></a>
## Attributes

| Attribute | On | Meaning |
|---|---|---|
| `#[Process]` | class | The class is a process manager. It goes on the concrete class itself; it extends nothing from the library. |
| `#[Start]` | method | Reacts to the event in its parameter type by beginning a new process. |
| `#[Start(correlate: 'p')]` | method | …and correlates the process with the event's property `p`. |
| `#[Step]` | method | Continues a running process with the event its own command caused. |
| `#[Step(correlate: 'p')]` | method | Continues the running process correlated with the event's property `p`. |
| `#[Persistent]` | class | The process may wait for an event of a later request; it is stored in between. Subclasses inherit it. |

<a id="decisions"></a>
## What a handler returns

A handler decides by what it returns; its return type declares what it can decide.

| Return type | The handler decides |
|---|---|
| `void` | nothing. |
| A command or integration event class, e.g. `ReserveStock`; `?ReserveStock` | that message; with `null`, nothing. |
| A union of them, e.g. `ShipOrder\|OrderRejected` | one of those messages. |
| `Completion`, or a union naming it, e.g. `ReserveStock\|Completion` | to complete the process, after the messages given to it: `new Completion(new ShipOrder($id))`. |
| `iterable` or `Generator`, with `yield` | the messages it yields, in order. A generator handler does not complete the process and returns nothing. Declare the messages with `@return iterable<ReserveStock\|ShipOrder>` for static analysis. |

`Completion` takes commands and integration events in its constructor and keeps them, in order, in `messages`.

A property named like a correlation its handlers use correlates the process with its value once it is neither `null`
nor `''`: with `#[Step(correlate: 'transferId')]`, a handler that sets `$this->transferId` correlates the process by
`transferId`. Static analysers see such a property as written only; it is read by the library.

<a id="driving-methods"></a>
## Methods for applications and tests

`ProcessInstance` runs one process object. `releaseMessages()` and `snapshot()` are refused while a handler of the
same instance executes.

| Method | Effect |
|---|---|
| `ProcessInstance::of(object $process)` | A process that has not started, on a new object of a `#[Process]` class. |
| `ProcessInstance::restored(object $process, ProcessSnapshot $snapshot)` | A stored process continuing on a new object. If the snapshot cannot be restored, the exception propagates and there is no instance. |
| `process` | The process object. |
| `handle(DomainEvent $event)` | Delivers the event to the handler declared for its class and records what it returns. |
| `releaseMessages(): list<Command\|IntegrationEvent>` | Returns the recorded commands and integration events in the order decided, and forgets them. |
| `hasCompleted(): bool` | Whether the process has completed. |
| `isCorrelatedWith(Correlation $correlation): bool` | Whether the correlation identifies this process, also after it has completed. A failed handler leaves none it brought. |
| `assertCompleted()` | Throws, naming the last handler and the remaining steps, unless the process has completed. A failed process says where it failed instead. |
| `snapshot(): ProcessSnapshot` | The running persistent process as data, for a `ProcessStore`. Changes nothing, so it can be retried. `new` unless the instance was restored. |

<a id="rules"></a>
## Rules

**Definition** — checked once per class (`ProcessDefinition::of()`, or `ProcessInstance::of()`); a violation throws
`InvalidProcessDefinition`:

1. The class is concrete and marked `#[Process]` itself, with at least one `#[Start]`. PHP does not inherit
   attributes: a parent class is a plain class whose handlers and state its subclasses inherit.
2. A handler is a `public`, non-static method with exactly one parameter, typed with a concrete class implementing
   `DomainEvent`.
3. A handler declares a return type from [what a handler returns](#decisions). A class that is both a command and an
   integration event is refused, and so is a generator declared other than `iterable` or `Generator`.
4. A process with `#[Step]` handlers has a handler whose return type names `Completion`.
5. A method is either `#[Start]` or `#[Step]`, and each event class is handled by one method only. An override of a
   handler repeats its attribute.
6. A `correlate` property is a public, non-static property of the handler's event class. A process property of that
   name is neither promoted by the constructor, `readonly` nor `static`.
7. A `#[Persistent]` process has at least one `#[Step(correlate: ...)]`.
8. Every state property of a `#[Persistent]` process has a default value, and its name is unique in the class
   hierarchy. A subclass may redeclare an inherited protected or public state property, e.g. to change its default.

**Lifecycle** — a violation throws `ProcessContractViolation`:

9. A start handler runs on a new instance only; a step only after the start; nothing after the completion or after a
   failure.
10. An event is matched by its exact class: an event without a handler — including a subclass of a handler's
    parameter type — is refused.
11. While a handler executes, no event can reach the same instance, and its `releaseMessages()` and `snapshot()` are
    refused.
12. A handler is all-or-nothing: if it throws, also while yielding, its messages, completion and correlations are
    discarded, and the instance refuses further events. A generator handler that yields something other than a
    command or integration event, or returns a value, fails the same way.
13. A process without `#[Step]` handlers completes after its start handler.

**Correlation:**

14. A correlated handler refuses an event that carries no value in the property (`null`, `''`, or a `Stringable`
    that renders `''`).
15. A correlated step refuses an event whose value differs from the process's correlation, or when the process was
    never correlated by that property.
16. A correlation keeps its value once set: a property named like it may not change to another value. Setting it back
    to `null` keeps the correlation.
17. Values may be `int`, `string`, `IntValue`, `StringValue` or `Stringable`, and are compared as strings.

**Persistence:**

18. The state of a persistent process is every property of its class and parents that is neither promoted by the
    constructor, `readonly` nor `static` — including private properties of parent classes. A dependency assigned in
    the constructor body is state unless it is `readonly`.
19. Only a running `#[Persistent]` process whose messages have been released, and which is correlated by a property
    one of its correlated steps uses, can be snapshotted.
20. A snapshot is restored on a new object of the same class. Stored values for properties the class no longer has
    are ignored; properties missing from the snapshot keep their default.
21. A snapshot is `new` unless its instance was restored from a stored snapshot. To continue a process after saving
    it, restore it on a new object. What a store refuses is part of [its contract](adapter.md#store).

<a id="types"></a>
## Supporting types

| Type | Purpose |
|---|---|
| `ProcessDefinition` | The specification of a class: `of($class)`, `handlers()`, `handlerFor($event)`, `steps()`, `hasSteps()`, `persistent`, `correlationsOf($process)`, `stateOf()`, `restoreState()`. |
| `ProcessHandler` | One handler: `method`, `eventClass`, `starts`, `correlatesBy`, `completes`, `yields`, `correlationOf($event)`. |
| `Correlation` | `property` and `value`: `of($property, $value)`, `carriedBy($event, $property)`, `held($property, $value)`, `equals()`, `isAmong($correlations)`. |
| `ProcessSnapshot` | `process` (class), `correlations`, `state` (by property name), `new`. |
| `ProcessStore` | Port to keep waiting processes: `find($process, $correlation)`, `save($snapshot)`, `remove($process, $correlation)`. See [driving process managers](adapter.md#store). |

<a id="exceptions"></a>
## Exceptions

Each message says what happened and what to change.

| Exception | Extends | Thrown when |
|---|---|---|
| `Exception\InvalidProcessDefinition` | `LogicException` | A definition rule (1–8) is broken. |
| `Exception\ProcessContractViolation` | `LogicException` | A lifecycle, correlation or persistence rule (9–20) is broken, or `assertCompleted()` finds the process running. |
| `Exception\CorrelationConflict` | `RuntimeException` | Abstract: a `ProcessStore` refuses a snapshot whose correlation identifies another stored process. `of($snapshot, $correlation)` picks the subclass. |
| `Exception\ProcessAlreadyStored` | `CorrelationConflict` | …and the snapshot is new — usually a start event delivered twice. |
| `Exception\CorrelationTaken` | `CorrelationConflict` | …and the snapshot is of a continued process. |

For causes and fixes by symptom, see [troubleshooting](how-to.md#troubleshooting).
