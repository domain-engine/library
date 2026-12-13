# Driving process managers

*For whoever connects process managers to the application's framework — usually once per application. Writing
process managers does not require this page.*

The library has no runner: delivering events and dispatching decisions is a small piece of your application,
typically a listener of its domain event bus. A complete one with persistence, used by the library's tests, is fit
to copy:
[`SynchronousProcessManagers.php`](../../tests/Workflow/Process/Synchronous/SynchronousProcessManagers.php)
(with [`InMemoryProcessStore.php`](../../tests/Workflow/Process/Store/InMemoryProcessStore.php)).

## What the adapter does

At boot, call `ProcessDefinition::of($class)` for every process class: an invalid class fails at boot instead of on
its first event, and `handlers()` lists the event classes to subscribe it to.

Then, for every domain event and every registered process class:

1. **Find the handler:** `ProcessDefinition::of($class)->handlerFor($event)`. None: skip.
2. **A start** (`$handler->starts`): create a new process object, wrap it with `ProcessInstance::of()` and
   `handle()` the event.
3. **A step:** find the process(es) it continues and `handle()` the event:
   - `$handler->correlatesBy === null` — the process whose released command caused this event (in a synchronous
     adapter: the innermost one whose messages are being dispatched);
   - otherwise — `$handler->correlationOf($event)`; `null` means the event belongs to no process. Look among the
     instances in memory with `isCorrelatedWith()`; one found there that has completed receives nothing, because its
     old snapshot stays in the store until step 5. Only if none is found, look in the store with
     `ProcessStore::find()` and continue the snapshot on a new object with `ProcessInstance::restored()`.
4. **Dispatch** `releaseMessages()` through your `CommandBus` and `IntegrationEventBus`. Commands may cause further
   events, which go through the same steps.
5. **When the event that brought the process is processed:**
   - completed → forget it, and `ProcessStore::remove()` it if it came from the store;
   - not completed and `ProcessDefinition::of($class)->persistent` → `ProcessStore::save($instance->snapshot())`;
   - not completed otherwise → `assertCompleted()`, which throws an explanation: nothing can reach it any more.

Process each incoming event in one database transaction: the store locks a process it finds until that transaction
ends, so an event of the same process arriving concurrently waits for it. Exceptions from handlers, from dispatching
or from the store propagate; let your transaction roll back.

<a id="async"></a>
## When messages travel asynchronously

When commands or events go through a queue, an event may arrive in a later request, more than once, or out of order:

- **A causal step** (`#[Step]` without `correlate`) reaches only a process in memory. The outcome of a command handled
  asynchronously arrives in a later request: give that step `correlate`.
- **A failing step** propagates. Once your transaction rolls back, the store holds the process as it was, so delivering
  the event again retries the step.
- **A step delivered again** after its process completed finds nothing and is ignored.
- **A start delivered again** while its process waits fails with `ProcessAlreadyStored`; skip it. After the process
  has completed, the same start begins a new process: if your transport redelivers messages, deduplicate them before they
  reach the adapter, for example with an inbox table.
- **A step that arrives before its start** finds no process and is ignored; the process then waits for it in vain.
  Deliver the events of one process in order.

<a id="workers"></a>
## Long-running workers: RoadRunner, FrankenPHP, Swoole

In a worker, the same services serve request after request, so nothing of one request may stay for the next:

- **The library** remembers nothing between requests except the definition `ProcessDefinition::of()` reads once per
  class, which never changes. Reading the definitions at boot warms the worker.
- **Process objects** belong to one process instance. Create a new one for every start and every restore, never a
  shared service: an object holds the state of its case, and a shared one would carry it into the next case.
- **The adapter** holds the processes of the event in flight. A request that ends, also by an exception, leaves
  nothing behind; one aborted without unwinding — a timeout, a cancelled coroutine — can. Implement Symfony's
  `ResetInterface`, as the reference adapter does, and forget them in `reset()`. Symfony resets such services between
  requests on every worker runtime; elsewhere, call `reset()` when a request ends.
- **One request at a time per adapter.** RoadRunner and FrankenPHP's worker mode serve one request at a time per
  worker, and so does Swoole unless coroutines serve several requests in one worker at once. Then the processes in
  flight of those requests would mix: create the adapter per request (a request-scoped service), and give each
  coroutine its own database connection — a PDO connection cannot be shared between coroutines.
- **The store** may keep its connection across requests; each request still runs in its own transaction.

<a id="store"></a>
## Implementing `ProcessStore`

`ProcessStore` keeps waiting processes as `ProcessSnapshot`s: the process class, its correlations and its state by
property name. A reference implementation on native PDO, with its schema, is fit to copy:
[`PdoProcessStore.php`](../../tests/Workflow/Process/Store/PdoProcessStore.php). Whatever you implement, extend
[`ProcessStoreContractTestCase`](../../tests/Workflow/Process/Store/ProcessStoreContractTestCase.php) with your store
to test it against the contract below.

### The contract

- A correlation identifies at most one stored process of a class, also while events are processed concurrently.
- `find()` looks the process up and locks it until the caller's transaction ends, so a concurrent event of the same
  process waits, then sees what was stored or removed.
- `save()` replaces the stored process the snapshot was restored from, and adds the correlations it gained — a
  process never loses one. When a correlation of the snapshot identifies another stored process, throw
  `CorrelationConflict::of($snapshot, $correlation)`. That is `ProcessAlreadyStored` for a `new` snapshot — a start
  event was delivered twice — and `CorrelationTaken` for a continued one.
- A snapshot you read back is not new: construct it without the `new` argument.
- `snapshot()` changes nothing, so the adapter may take it again to retry a failed `save()`. Its `new` comes from
  whether the instance was restored, so after saving a new process, continue it by restoring a new object from the
  store — saving the same instance again would be refused as a duplicate start.
- `remove()` forgets the stored process identified by the correlation.
- Store the state however suits you: one column per property, a JSON column, or `serialize()`. Values are what the
  process keeps in its properties — scalars, arrays and value objects.
- If messages leave the request asynchronously (a queue), save the snapshot in the same transaction as those
  messages, before they are dispatched.

### Building on SQL

- Lock in `find()` with `SELECT … FOR UPDATE`. SQLite has none: open the transaction with `BEGIN IMMEDIATE`, which
  takes the database's write lock before `find()`.
- Keep correlations unique with a unique key on (process, property, value), and turn its violation into the
  `CorrelationConflict`. A lookup alone is not enough: a process that does not exist yet cannot be locked, so two
  concurrent starts both find nothing.
- When you update a process, leave the rows of the correlations it keeps untouched: on PostgreSQL, a `find()` that
  waited on a deleted row finds nothing, even if an equal row was inserted meanwhile.
- Compare correlation values exactly. On MySQL, create the tables from `PdoProcessStore::SCHEMA_MYSQL`: the default
  collations ignore case and accents, and `TEXT` holds only 64 KB of state.
- With `serialize()`, pass `allowed_classes` to `unserialize()`, as the reference store does with the state classes
  it is given: otherwise whoever can write to the table can make it instantiate any class.

If you copy the PDO store, copy
[`PdoProcessStoreTestCase`](../../tests/Workflow/Process/Store/PdoProcessStoreTestCase.php) too: it checks these points
against your database.

## Processes that wait forever

A process whose awaited event never comes stays in the store. Removing stale processes, for example after a time
limit, is up to your application for now.
