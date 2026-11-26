# Design: Process Manager

Status: accepted · 2026-11-23
This page records *why*; *how* is in the [end-user documentation](../docs/README.md).

## 1. Scope

Following the [principles](README.md#principles), the pattern and its ports are in the library; running, creating and
storing processes belongs to the application —
[the split](../docs/process-managers/explanation.md#what-is-yours-and-what-is-the-librarys).

## 2. Evidence

core-api was read as evidence of *use*, not as an implementation to copy: 29 process managers in production and a
draft of persistent processes (`PersistentProcess` with a database repository).

| Observation | Consequence |
|---|---|
| 27 of 29 are single-step reactions ending with `end()` on every branch | A process without steps ends by itself. |
| 2 of 29 keep state in properties between steps | One instance is one process instance; state is plain properties. |
| One class reacts three times to the same event | One handler per event class; unrelated reactions are separate policies. |
| Some inject `CommandBus` | Decisions only through `send()` / `publish()`; direct dispatch coming back is refused as re-entry. |
| `send()` is always the last statement before `end()` / `return` | Recording decisions instead of dispatching changes nothing for existing code. |
| A singleton with `isStarted` skips a start while running; state reset by hand | The lifecycle belongs to the instance; a second start needs a new instance. |
| Completion checked in `__destruct` | The process explains itself (`assertEnded()`); the adapter decides when not ending is an error. |
| Draft: every persistent process writes `store()`, `restore()`, `reset()` by hand | State is captured and restored automatically; defaults replace `reset()`. |
| Draft: `#[RunIdKey]` names the event property carrying the process id; `RunId` normalises ids | Already covered by `#[Step(correlate: ...)]` and `Correlation`. |
| Draft: a null id or an unknown row means the event is ignored | An event carrying no identifier belongs to no instance. |
| Draft: `#[Persistent(table)]`, `#[Identifier(column)]`, `ProcessTable` | Tables and columns are adapter configuration; the pattern only knows that a process may wait. |

## 3. Decisions and rejected alternatives

| Decision | Alternative rejected | Why |
|---|---|---|
| No runner, factory, store implementation or id generator in the library | A synchronous runner in the library (first iteration) | Running processes is an adapter concern; it would tie the library to one execution model. |
| The instance owns lifecycle, decisions and correlations | A separate run object attached to the instance | Splitting state from the object needed hidden access and made the pattern untestable without a runtime. |
| Decisions are recorded and released | `send()` dispatching through an injected bus | Keeps the pattern free of ports, makes handlers atomic, and is the outbox a persistent adapter needs. Observable order is unchanged. |
| One handler per event class | Several start handlers for one event | Required for an unambiguous `handle(event)`. |
| Explicit `end()` for processes with steps | Implicit end when "nothing is awaited" | Forgetting an `await` would fail silently; forgetting `end()` is explained by `assertEnded()`. |
| Exact event class matching | `instanceof` matching | One event could reach several handlers through its hierarchy. |
| `ProcessDefinition` in the library | Every adapter reading the attributes | The specification has one meaning; the pattern and the adapters must not read it differently. All reflection lives there, so `ProcessManager` contains none. |
| A lifecycle enum (`ProcessStatus`) | Separate `started` / `ended` / `failed` flags | One field answers "what may happen next"; a failure can no longer leave `ended` set. |
| Persistence is one attribute, `#[Persistent]`, on an ordinary process or one of its parents | A `PersistentProcess` base class (draft) | Turning a process persistent must not change how it is written, tested or read. Handlers and state are inherited, so the attribute is too. |
| State = properties that are not promoted, `readonly` or `static`; each with a default | Hand-written `store()` / `restore()` / `reset()` (draft); an explicit state object | Zero mapping code means no forgotten field; defaults are the initial state and make adding a property to a stored process safe. An extra state class would double every process. |
| Identity of a stored process = its correlations | A dedicated `#[Identifier]` / `RunId` (draft) | Correlations already identify instances for routing; a second identity would have to be kept in sync and carried through commands and events. |
| `ProcessStore` holds `ProcessSnapshot` data | A repository returning process managers | Processes have service dependencies; a store that returns data needs no container, and the adapter creates the instance as it does for a start. |
| An ended process is removed from the store | `EndWith::KeepState` (draft) | A row that must outlive the process is a business record and belongs to a command handler. |
| Snapshot only of a running process with released messages, correlated by a property one of its correlated steps uses | Store whatever is asked; or any correlation is enough | Each refused case would lose something silently: a process no event can find (also after a typo in `correlate()`), dropped messages, or an ended process left waiting. |
| A snapshot says whether its process is `new`; a store refuses a new process whose correlation is taken | Last write wins; a version number | A start event delivered twice would silently replace a waiting process. A flag answers exactly that question. |
| `find()` locks the stored process until the caller's transaction ends; correlations are kept unique by the storage's key | No locking (given 2026-11-23, replaced 2026-11-26); optimistic locking with a version on `ProcessSnapshot` | A concurrent event of the same process waits instead of failing, so adapters need no retry loop. A lookup cannot lock a process that does not exist yet, so only a unique key stops two concurrent starts. |
| A store refuses a continued snapshot whose correlation identifies another stored process (`CorrelationTaken`) | Replace the other process; leave it to the storage | Replacing silently loses a waiting process, and a raw key violation explains nothing. |
| `CorrelationConflict::of($snapshot, $correlation)` picks `ProcessAlreadyStored` or `CorrelationTaken` (2026-11-26) | Every store chooses the exception itself | The choice depends only on `$snapshot->new`; written in each store, it was repeated three times in the reference stores alone. The common parent also lets an adapter catch both. |
| `isCorrelatedWith()` answers identity, also after the process has ended; a failed handler or `restore()` discards its correlations (2026-11-26) | `false` unless the process is running | An adapter must recognise a process that ended during the request, or it restores it again from the snapshot still in the store; with the old answer it had to track the correlations itself. |
| `releaseMessages()` and `snapshot()` refused while a handler executes | Trusting that only drivers call public methods | Otherwise a handler could hand out its decisions before failing, breaking all-or-nothing. |
| Events matched by exact class, stated in the reference | Polymorphic matching | Unchanged decision; it surprised PHP developers when it was documented only here. |
| A stored property the class no longer has is ignored; a new property keeps its default | Refuse snapshots that do not match the class | Deploying a changed process must not make stored processes unloadable; renames are migrations ([how-to](../docs/process-managers/how-to.md#change-persistent)). |
| An event without identifier belongs to no instance | Throw on a null correlation value | Events of entities not linked to a process (a transfer without reference) are normal, not errors. |

## 4. What remains open

| Concern | Direction |
|---|---|
| Causal steps across requests | Not supported by the pattern: a stored process is found only by correlation. An adapter may carry an instance id as causation metadata on released commands and the events they cause, but correlation stays the portable way. |
| A process that waits forever | Time-outs as a pattern concept (a deadline recorded like a message), once a use case exists. Until then the application removes stale processes (end-user docs, adapter page). |
