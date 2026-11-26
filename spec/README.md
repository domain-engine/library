# Spec — maintainer context

Everything needed to continue work on this library that is not meant for its users. End-user documentation lives in
[`docs/`](../docs/README.md) and never links here.

| Page | Contents |
|---|---|
| [decisions.md](decisions.md) | Directives and decisions of the project owner, in order, with their consequences |
| [process-manager-design.md](process-manager-design.md) | Why the process manager is designed as it is: evidence, decisions, rejected alternatives, open points |
| [roadmap.md](roadmap.md) | Promoting core-api abstractions into the library: findings, work slices, status, open questions |
| [documentation.md](documentation.md) | Who reads `docs/`, how to write for them, where each kind of content goes |
| [tools/](tools) | `mutation-check.py`, `check-docs.py` |

<a id="principles"></a>
## Principles

The library is *"a framework agnostic structure providing domain concepts specifications"* — the inside of a hexagonal
application. It contains:

- **patterns** developers extend or implement (value objects, aggregate roots, process managers, use cases), with the
  behaviour intrinsic to the pattern (recording events, recording decisions, lifecycle, invariants);
- **ports** application code depends on (`CommandBus`, `EventBus`, `IntegrationEventBus`, `ProcessStore`, ...).

It contains **no adapters**: no buses, middlewares, class discovery, DI factories, persistence, id generation or
wiring. Those belong to the application (core-api's `Infrastructure`), or later to a separate bridge package. Tests and
test doubles live in `tests/` only.

A change belongs here when a second, unrelated application would need exactly the same *concept*; it belongs to the
application when it decides *how* something runs.

Priorities, in order: the developer experience of the library's users; then the readability of the base classes they
open to understand it (`ProcessManager` contains no reflection — that lives in `ProcessDefinition`).

core-api is evidence of how the patterns are used, not a template to copy.

<a id="conventions"></a>
## Conventions

Code (carried over from core-api's rules, plus the library's own):

- No `else`, `elseif`, `switch`, or `match` replacing a switch: early returns, or default-then-override.
- `??` only for a default or `?? throw`; never `?:` / `??` to choose between business alternatives.
- No `empty()`, native `assert()`, references (`&`); no `And` / `Or` in method names (test names included).
- Value objects: public readonly promoted properties, no getters.
- **Process manager classes are named in the present continuous**: `OrderFulfilling`, `PrepaidOrderFulfilling`,
  `OrderConfirming` — they describe something ongoing. `docs/` shows this through its examples only and never states
  it as a rule. Handlers are `protected` and named `on<Event>`; events are in the past tense, commands imperative.
- Exceptions: named constructors whose message says what happened, why, and how to fix it. `LogicException` for
  programming errors, `RuntimeException` for runtime conditions (`ProcessAlreadyStored`).
- Self-explanatory code; docblocks on the public API, inline comments only where code cannot say it.
- PHP 8.2 compatible: no typed class constants, no `#[\Override]`.
- PHPStan level max with no ignores in `src/`; in `tests/`, only inline ignores with a reason.
- `use` statements sorted; one class per file (fixtures in `Fixture/` folders).
- Persistence examples and reference adapters use native PDO only, never a third-party query builder.
- Test fixtures use the online-shop domain; tutorial snippets must be fixture or test code
  (`tests/Documentation/TutorialSnippetsTest.php`).

## Layout

```
src/Domain/                 AggregateRoot, RecordsEvents, DomainEvent, Value, Value/{Int,String,Bool}Value
src/Application/            Command, CommandHandler, CommandBus, EventBus, IntegrationEvent, IntegrationEventBus
src/Workflow/               Start, Step, Persistent
src/Workflow/Process/       ProcessManager, ProcessDefinition, ProcessHandler, ProcessStatus, Correlation,
                            ProcessSnapshot, ProcessStore, Exception/
tests/Domain/               value objects, RecordsEvents
tests/Workflow/Process/     pattern tests; Fixture/ (shop domain); Synchronous/ (reference adapter);
                            Store/ (in-memory and native PDO stores, ProcessStoreContractTestCase)
tests/Documentation/        tutorial snippets are test-suite code
docs/                       end-user documentation (Diátaxis)
spec/                       this folder
```

## Toolchain

The host PHP lacks `dom`, `xml`, `xmlwriter` and `mbstring`, which PHPUnit needs; the Docker images `php:8.2-cli`,
`php:8.3-cli` and `php:8.4-cli` are available locally. Composer is not installed: download `composer.phar` from
getcomposer.org, verify its SHA-256, and install on the host (it has `unzip`; the images have no `zip`):

```bash
php composer.phar install --ignore-platform-req=ext-dom --ignore-platform-req=ext-xml \
    --ignore-platform-req=ext-xmlwriter --ignore-platform-req=ext-mbstring
```

## Before a change is done

`composer hooks` installs the pre-commit hook of `.githooks/` once per clone: on every commit it checks the staged PHP
files (syntax, code style, conventions), runs PHPStan and PHPUnit, and checks the links when Markdown is staged.
`git commit --no-verify` skips it. CI (`.github/workflows/ci.yml`) runs the same checks and the slow ones:

```bash
composer check                          # code style, conventions, PHPStan, PHPUnit, doc links (the hook's checks)
composer cs:fix                         # fixes the code style (.php-cs-fixer.dist.php: PER-CS 2.0 as the code is written)
for v in 8.2 8.3 8.4; do docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app php:$v-cli vendor/bin/phpunit; done
spec/tools/database-tests.sh            # PdoProcessStore also on MySQL 8.4 and PostgreSQL 17, in Docker
spec/tools/runtime-smoke.sh             # the reference adapter under real RoadRunner, FrankenPHP and Swoole workers
python3 spec/tools/mutation-check.py    # 0 survived; add an entry for every new rule
python3 spec/tools/check-docs.py        # links resolve; review repeated phrases
```

`spec/tools/check-conventions.php` checks the conventions above that a style fixer cannot (no `else`, `switch`,
`match`, `empty()`, `assert()`, references, `And` / `Or` in method names, `#[\Override]`; one class per file).
Dependencies resolve for PHP 8.2 (`config.platform` in `composer.json`), the lowest version the library supports.

## Related project

core-api: `/home/pepies/project/coreapi-v3`. Its process managers are in `app/src/application/*/Process/`, the base
classes and the persistent-process draft in `app/src/application/Common/Workflow/`, the wiring in
`app/src/infrastructure/Factory/Services/EventBusFactory.php`. Its process store is to be a native PDO adapter based on
`tests/Workflow/Process/Store/PdoProcessStore.php`.
