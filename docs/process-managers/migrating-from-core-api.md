# Migrating from core-api process managers

*For core-api developers moving existing process managers to this library. New code starts with the
[tutorial](tutorial.md).*

| core-api | Library |
|---|---|
| `end()` in every handler, on every branch | Only in multi-step processes. Calling it in a policy is harmless. |
| Several `#[Start]` handlers for one event in one class | One handler per event: split unrelated reactions into separate policies, or merge them into one handler. |
| `send()` dispatched immediately through an injected bus | `send()` records; the adapter dispatches after the handler. Same order. |
| A start during a running process was skipped silently | Every start is a new instance; starting a running instance is refused. |
| State reset by hand (`ResetInterface`) | Not needed: one instance per process instance. |
| `CommandBus` / `IntegrationEventBus` injected into some process managers | `send()` / `publish()`. |
| Completion checked in `__destruct` | The adapter calls `assertEnded()` when nothing can reach the instance any more. |
| `PersistentProcess` base class, `#[Persistent(table: ...)]` | Any process with `#[Persistent]`; the table is the store adapter's configuration. |
| `store()` / `restore(array $row)` / `reset()` written per process | Nothing: the state properties are stored and restored automatically; defaults replace `reset()`. |
| `#[Identifier]` property with a `RunId`, `#[RunIdKey('deliveryId')]` | Correlations: `#[Start(correlate: ...)]` or `correlate()`, and `#[Step(correlate: 'deliveryId')]`. |
| A null `RunId` or an unknown row: the step is ignored | The same: an event without identifier, or with one no stored process has, reaches no instance. |
| `ProcessRepository` with `find` / `persist` / `delete` by table and identifier | `ProcessStore` with `find` / `save` / `remove` by correlation, implemented on native PDO — see the [reference store](../../tests/Workflow/Process/Store/PdoProcessStore.php). |
| `send()` writes the row before dispatching | The adapter saves the snapshot before dispatching released messages that leave the request. |
| `end(EndWith::DiscardState)` / `KeepState` | An ended process is removed from the store. A record that must outlive the process is written by a command handler. |
| `ProcessManager::handleEvent($event, $method)` + `setCommandBus()` called by `EventBusFactory` | The adapter uses `ProcessDefinition`, `handle()` and `releaseMessages()`. |

The adapter that replaces `EventBusFactory`'s registration of process managers is described in
[driving process managers](adapter.md).
