# Writing documentation

How the end-user documentation in `docs/` is written, and why. Follow it when adding or changing a page.

## Who reads it

| Reader | Knows | Wants |
|---|---|---|
| **Newcomer** — most readers | PHP, a framework, controllers, services, repositories, event listeners, queue jobs | to change or write a process without breaking anything |
| **DDD practitioner** | the tactical patterns | the exact semantics, quickly |
| **Adapter author** | the framework of the application | the contract to drive process managers, once |

Write for the newcomer first; the others are served by the reference and the adapter page. Maintainers are not an
audience of `docs/`: their context lives in `spec/`.

## How a newcomer reads DDD words

They map every new word to one they already know — often the wrong one: a *command* becomes a console command, a
*policy* an authorization policy, an *aggregate* `GROUP BY`. The "Careful: it is *not*" column of
[Concepts](../docs/concepts.md) names these false friends; extend it whenever a new term appears.

## What overwhelms, what levels up

| Overwhelms | Levels up |
|---|---|
| Several new terms in one sentence | One new idea per section, defined where it first appears |
| Architecture vocabulary before any code (hexagonal, ports, adapters) | A working example first, the vocabulary after |
| Rules tables before the reader has built anything | Rules learned by doing, with a link to the full list |
| Two audiences on one page (writing processes and driving them) | One audience per page |
| Edge cases up front (re-entry, failure states, routing variants) | Edge cases in recipes and troubleshooting, found when needed |
| Changing example domains | One running example: the online shop order |
| Rules without reasons | One sentence of *why* at the point of need |
| Errors described by class name | Troubleshooting by symptom, quoting the message |

## Where things go

The pages follow the four kinds of documentation of the [Diátaxis](https://diataxis.fr/) framework, plus a primer:

| Kind | Page | Answers |
|---|---|---|
| Primer | [Concepts](../docs/concepts.md) | What do these words mean? |
| Tutorial | [process-managers/tutorial.md](../docs/process-managers/tutorial.md) | Can you show me, step by step? |
| How-to | [process-managers/how-to.md](../docs/process-managers/how-to.md) | How do I do X? Why does Y fail? |
| Reference | [process-managers/reference.md](../docs/process-managers/reference.md) | What exactly does Z do? |
| Explanation | [process-managers/explanation.md](../docs/process-managers/explanation.md) | How should I think about it? |

Pages for a specific audience: [adapter.md](../docs/process-managers/adapter.md) and
[migrating-from-core-api.md](../docs/process-managers/migrating-from-core-api.md).

## Rules

1. **One fact, one place.** Rules live in the reference; other pages link to it.
2. **Follow the reading path.** Don't re-explain what the previous page of the path taught; a recap may only add
   insight.
3. **Show, then explain.** Code before tables; the simplest case before variations.
4. **One running example.** Use the online shop of the test fixtures (`tests/Workflow/Process/Fixture/`), with the
   same class names. Company-specific domains belong only on the migration page.
5. **Tutorial code is tested code.** Every PHP block of the tutorial must be code of the test suite;
   `tests/Documentation/TutorialSnippetsTest.php` fails otherwise. Mark omitted code with a line `// ...`.
6. **Plain words.** Short sentences, active voice, "you". A term is introduced with its plain meaning.
7. **Close each tutorial step with what was learned**, in one or two sentences.
8. **Name errors by what the developer sees** — the message — and give the fix.
9. **Code comments point to the docs** (`Learn:` the tutorial, `Look up:` the reference) instead of repeating them.
10. **End users only.** Design rationale, plans, history and maintainer notes go to `spec/`; `docs/` never links there.
11. **Conventions are shown, not stated.** Examples follow the [code conventions](README.md#conventions) — process
    manager classes named in the present continuous, for instance — but `docs/` never spells them out as rules.
