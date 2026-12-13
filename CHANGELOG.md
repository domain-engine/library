# Changelog

## Unreleased — next major version

Code written against the previous release needs the changes below. Release this as a new major version.

### Breaking changes

| Before | Now | What to do |
|---|---|---|
| A process manager extended `ProcessManager` (and through it `Workflow\Orchestrator`) and implemented `end()`, `send()` and `publish()`. | Both classes are removed. A process manager is a plain class marked `#[Process]`. Its `public` `#[Start]` / `#[Step]` handlers return what they decide: a command or integration event, several yielded by a generator, or a `Completion` holding the last ones. A `ProcessInstance` runs it. | Remove `extends ProcessManager`, your `end()`, `send()` and `publish()` implementations, and any bus injected for them. Mark the class `#[Process]`, make the handlers `public`, and return what they sent; return `new Completion(...)` where the process ended. Otherwise PHP fails with *"Class "…\ProcessManager" not found"*. See the [tutorial](docs/process-managers/tutorial.md). |
| `#[CommandHandler(manualEventRelease: true)]` | `CommandHandler` takes no arguments. | Use `#[CommandHandler]`. Release an aggregate's events with `releaseEvents()` after saving it. With the argument, PHP fails with *"Unknown named parameter $manualEventRelease"*. |
| `IntValue` / `StringValue` `gt()`, `lt()`, `gte()`, `lte()` compared values of any two subclasses. | Comparing values of different classes throws `IncomparableValues`. | Compare values of one class only, or compare their `->value`s. |
| `StringValue` ordering compared numeric-looking strings as numbers (`'10' > '9'`). | Ordering is byte-wise, like `strcmp()`: `'10' < '9'`. | To order numbers, use an `IntValue`. |
| License: MIT | Non-Commercial Open License (NCOL) v1.0 | See [LICENSE](LICENSE). |

### Added

- Process managers: `#[Process]` classes whose `#[Start]` / `#[Step]` handlers return their decisions, run by
  `ProcessInstance`; correlation; `#[Persistent]` processes with `ProcessStore`. Start with the
  [tutorial](docs/process-managers/tutorial.md).
- `CommandBus`, `EventBus`, `IntegrationEventBus` interfaces and the `RecordsEvents` trait for aggregates.
