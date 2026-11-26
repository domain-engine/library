# Changelog

## Unreleased — next major version

Code written against the previous release needs the changes below. Release this as a new major version.

### Breaking changes

| Before | Now | What to do |
|---|---|---|
| `ProcessManager::end()` was `abstract protected`: every process manager implemented it. | `end()` is `final`, implemented by the library; it finishes the process. | Delete your `end()` implementations and call `$this->end()` in the handler that finishes the process. Otherwise PHP fails with *"Cannot override final method"*. |
| `ProcessManager` subclasses implemented `send()` and `publish()` from `Orchestrator`. | Both are `final` in `ProcessManager`: they record the message, and the adapter dispatches it after the handler. | Delete your implementations and any bus injected for them. See [driving process managers](docs/process-managers/adapter.md). |
| `ProcessManager` extended the abstract class `Workflow\Orchestrator`. | `Orchestrator` is removed. | Type-hint `ProcessManager` instead. Otherwise PHP fails with *"Class "…\Orchestrator" not found"*. |
| `#[CommandHandler(manualEventRelease: true)]` | `CommandHandler` takes no arguments. | Use `#[CommandHandler]`. Release an aggregate's events with `releaseEvents()` after saving it. With the argument, PHP fails with *"Unknown named parameter $manualEventRelease"*. |
| `IntValue` / `StringValue` `gt()`, `lt()`, `gte()`, `lte()` compared values of any two subclasses. | Comparing values of different classes throws `IncomparableValues`. | Compare values of one class only, or compare their `->value`s. |
| `StringValue` ordering compared numeric-looking strings as numbers (`'10' > '9'`). | Ordering is byte-wise, like `strcmp()`: `'10' < '9'`. | To order numbers, use an `IntValue`. |
| License: MIT | Non-Commercial Open License (NCOL) v1.0 | See [LICENSE](LICENSE). |

### Added

- Process managers: `#[Start]` / `#[Step]` handlers, correlation, `#[Persistent]` processes with `ProcessStore`.
  Start with the [tutorial](docs/process-managers/tutorial.md).
- `CommandBus`, `EventBus`, `IntegrationEventBus` interfaces and the `RecordsEvents` trait for aggregates.
