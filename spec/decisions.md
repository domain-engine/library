# Decisions

Directives of the project owner and the decisions that followed, in order. Design rationale of the process manager is
in [process-manager-design.md](process-manager-design.md); remaining work in [roadmap.md](roadmap.md).

All dated 2026-11-23.

1. **Goal.** Improve the library with the tactical-pattern abstractions applications need in production: extract the
   functionality developers need for readable domain code, then design the best base pattern.

2. **Abstractions, not runtime.** The library follows hexagonal architecture and provides patterns and ports only;
   tests stay in `tests/`. The first process-manager iteration was rejected and removed for this:
   `SynchronousProcessRunner`, `CloningProcessFactory`, `ProcessFactory`, `ProcessRun`, `ProcessId::generate()`
   and `Testing\ProcessScenario` (test tooling in `src/`). A synchronous reference adapter lives in `tests/` instead.

3. **Persistence.** A draft `PersistentProcess` base class is an implementation: abstract the persistence layer as a port
   (`ProcessStore`) and extend the process manager to persist its state, so an asynchronous event can continue it.
   Developer experience first, then the simplicity of `ProcessManager`. Before writing code or docs, check that
   existing code does not already cover it, and review for duplication. Outcome: `#[Persistent]`, automatic state,
   identity by correlation; `RunId`, `#[RunIdKey]`, `#[Identifier]`, tables and `EndWith` were not adopted (see the
   design notes).

4. **Documentation for people new to DDD.** Use common documentation strategies; analyse what overwhelms a developer
   without DDD knowledge and what levels them up. Then remove ballast — duplicated facts, wordy sentences, terms
   explained again after the reader learned them — following the reader's path, without oversimplifying. See
   [documentation.md](documentation.md).

5. **Naming.** A process manager class (since decision 11 marked `#[Process]`) is named in the present continuous
   (`PrepaidOrderFulfilling`), as it describes something long-running. The docs must not state this; readers pick it up from the examples.

6. **Review fixes.** A review of what the docs claimed against the code led to: driving methods refused inside
   handlers; snapshots only of a process findable by a correlated step; `ProcessSnapshot::$new` and
   `ProcessAlreadyStored` against duplicate starts; exact-class event matching documented; a hint for dependencies
   assigned in a constructor body; `#[Persistent]` inherited; ordering value objects of different types throws;
   `RecordsEvents`; `EventBus`; `#[CommandHandler]` without arguments; license NCOL v1.0 everywhere.

7. **Concurrency by locking (2026-11-26, replacing "no concurrency").** A correlation identifies one stored process
   also under concurrent events, and the `ProcessStore` port guarantees it: the store runs in the caller's
   transaction, `find()` locks what it finds (`SELECT … FOR UPDATE`), and `save()` relies on a unique key on the
   correlation, because a process that does not exist yet cannot be locked. A duplicate start fails with
   `ProcessAlreadyStored`, a continued process taking another's correlation with `CorrelationTaken`. Pessimistic
   locking, not versions: a waiting event simply waits, and no adapter needs a retry loop.

8. **Docs for end users, spec for maintainers.** Context not intended for the library's users — design, plans,
   history, writing guidelines, conventions, tooling — lives in `spec/`, kept complete for future reference.

9. **Native PDO.** The reference `ProcessStore` is a native PDO adapter
   (`tests/Workflow/Process/Store/PdoProcessStore.php`: portable queries, tested on SQLite, MySQL 8.4 and
   PostgreSQL 17 through `PdoProcessStoreTestCase`, locking included; `SCHEMA_MYSQL` gives MySQL exact comparison
   and room for large state). No third-party query builder is named or used anywhere.

10. **Long-running workers (2026-11-26).** RoadRunner, FrankenPHP and Swoole are supported without a runtime in the
    library (decision 2): `src/` keeps no state between requests except the immutable definitions cache, enforced by
    `tests/LibraryStateTest.php`; the reference adapter implements Symfony's `ResetInterface` (`symfony/service-contracts`
    in `require-dev` only, so `require` stays empty) to forget the processes of an aborted request; concurrent
    requests in one worker (Swoole coroutines) need an adapter each. `LongRunningWorkerTest` simulates aborted and
    interleaved requests with Fibers; `spec/tools/runtime-smoke.sh` checks the same under real RoadRunner 2024.3,
    FrankenPHP 1.14 (worker mode) and Swoole 6.3 (coroutines with hooks), each with one worker.

11. **Declarative process managers (2026-11-27).** A process manager no longer extends a base class: it is a plain
    class marked `#[Process]` whose handlers return their decisions, and `ProcessInstance` keeps the lifecycle around
    it. The abstract `ProcessManager` was removed without a compatibility layer, as nothing is released yet. From the
    options proposed, the owner chose: a returned `Completion` carrying the last messages (no `#[Ends]` attribute, no
    `End` name); generator handlers for several messages; return types checked when the class is read; a correlation
    learned while running as a process property named like it; `public` handlers; `ProcessInstance::of()` /
    `::restored()`; `#[Persistent]` kept; `#[Process]` on the concrete class only. The lifecycle vocabulary moved from
    *end* to *complete*. Rationale and rejected alternatives: [process-manager-design.md](process-manager-design.md).
