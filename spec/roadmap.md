# Roadmap: abstractions to add to `domain-engine/library`

Status: proposal, revised · 2026-11-23 — done: A1–A3, B1, C1, E (process manager with persistence).

## 0. Principle

See [the principles](README.md#principles): a change belongs here only if it is a pattern or a port.

## 1. Where we are

| Concept | Library |
|---|---|
| Command, CommandHandler attribute | **done**: marker and attribute without arguments |
| CommandBus, IntegrationEventBus ports | **done** |
| EventBus port (domain events) | **done** |
| Event capture for UseCase results | — |
| Transaction port, UseCase base | — |
| AggregateRoot | interface |
| Event recording | **done**: `RecordsEvents` trait |
| External publication guarantee | — |
| Process manager | **done**: pattern, `ProcessDefinition`, correlation, `#[Persistent]` with `ProcessStore` port ([docs](../docs/README.md)) |
| IntegrationEvent | marker in Application |
| Value objects | `BoolValue`, `IntValue`, `StringValue` |

## 2. Findings that shape the design

1. A process manager singleton silently skips a start while running; completion checked in `__destruct`; state reset
   by hand; reflection on every event. → **Done**: one instance per process instance, lifecycle owned by the
   instance, `assertCompleted()`, `ProcessDefinition` read once.
2. Event capture and transactions composed in both orders, and capture used without a transaction. → One blessed
   composition in the `UseCase` base (C3).
3. A transaction helper that ignores an open transaction; use case dependencies nullable and asserted at runtime. →
   UseCase base (C3).
4. Event capture that reads destructively and unscoped. → The port's contract (C2) defines scoped capture; the
   adapter implements it.
5. An `IntegrationEvent` contract living in infrastructure, imported by the application layer. → The library's
   `Application\IntegrationEvent` is the type to depend on (G1).
6. `IntValue` / `StringValue` order values of different classes while `eq()` refuses to (A3).

## 3. Target layout

```
src/
  Domain/
    AggregateRoot.php, DomainEvent.php, Value.php, Value/*    (exist)
    RecordsEvents.php                    B1  trait
    ExternallyObservable.php             B2  marker on aggregates
    ExternallyObserved.php               B2  marker on events
  Application/
    Command.php, CommandHandler.php, IntegrationEvent.php    (exist)
    CommandBus.php, IntegrationEventBus.php                  (done)
    EventBus.php                         C1  port
    UseCase/
      Transactional.php                  C3  port
      EventCapture.php                   C2  port
      UseCase.php                        C3  base pattern over the two ports
  Workflow/
    Orchestrator.php, Start.php, Step.php                    (done)
    Process/                                                 (done)
```

## 4. Work slices

Sizes: **S** ≤ ½ day, **M** ≤ 1 day. Every slice ends with `composer check` green, unit tests for what it adds, and
no class outside the principle in §0.

### Track A — Foundation

- **A1 · Tooling — done.** PHPUnit, PHPStan level max, `composer check`. The CI workflow (PHP 8.2–8.4) has not run
  yet: it runs on the first push.
- **A2 · Package truth — done.** NCOL v1.0 in `composer.json` (`LicenseRef-NCOL-1.0`), README and `LICENSE`.
- **A3 · Value object ordering — done.** `gt|lt|gte|lte` of `IntValue` / `StringValue` throw `IncomparableValues`
  for a different concrete class.

### Track B — Domain

- **B1 · `RecordsEvents` trait — done.**
- **B2 · External publication markers (S) — after B1.** `ExternallyObservable`, `ExternallyObserved extends
  DomainEvent`; `RecordsEvents` refuses a non-observed event on an observable aggregate with a library exception.
  The coverage check stays in the application.

### Track C — Application ports and base patterns

- **C1 · EventBus port; CommandHandler attribute — done.**
- **C2 · `EventCapture` port (S).** `during(callable $operation): CapturedEvents` — only events dispatched while
  `$operation` runs, nested calls independent; `CapturedEvents` value object (`ofType()`, `result`). The contract is
  documented and tested against an in-test fake; the implementation is the application's event bus adapter.
- **C3 · `Transactional` port + `UseCase` base (M) — after C2.** Non-nullable dependencies;
  `transactional(callable): T` joins an open transaction; `transactionalCapture(callable): CapturedEvents` as the
  single composition. Tests with in-test fakes: commit, rollback, join, capture isolation.

### Track E — Process manager — done

Pattern, specification, correlation and persistence as designed in
[`../design/process-manager.md`](process-manager-design.md); reference synchronous adapter with an in-memory store in
`tests/Workflow/Process/Synchronous/`.

### Track G — Integration events

- **G1 · Serialization contract (S) — needs Q6.** `normalize()` / `denormalize()` on `IntegrationEvent` or a
  separate `Normalizable`.

## 5. Open questions (recommendation first)

- **Q6 IntegrationEvent serialization** → Separate `Normalizable`, so the marker stays transport-agnostic.

Answered: no runtime in the library (§0); a start on a running process is refused, every start is a new instance;
`publish()` stays — publishing is a recorded decision like sending (`Orchestrator`, which only declared `send()` and
`publish()` for `ProcessManager`, was removed on 2026-11-26); license NCOL (Q1);
`CommandHandler` without arguments (Q2); ordering value objects of different types throws (Q7).

## 6. Order

```
A2, A3
B1 ── B2
C1
C2 ── C3
E (done)
G1
```
