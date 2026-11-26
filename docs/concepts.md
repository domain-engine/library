# Concepts: the building blocks in plain words

The few ideas this library is built on, in words you already know. Come back when a term looks unfamiliar.

## Why small building blocks?

In a typical application a controller calls a service, and the service changes some database rows. That works until
the business rules grow. Then one service does everything — checks the stock, charges the customer, sends e-mails,
calls other systems — and becomes hard to read and risky to change.

This library offers a different shape: **small objects with one job each, passing messages to each other**.

```mermaid
flowchart LR
    C["Command<br/><i>ReserveStock</i>"] --> H[Command handler]
    H --> A["Aggregate<br/><i>Stock</i>"]
    A -- records --> E["Domain event<br/><i>StockReserved</i>"]
    E --> P["Process manager<br/><i>OrderFulfilling</i>"]
    P -- sends --> C2["Command<br/><i>ChargePayment</i>"]
    P -- publishes --> I["Integration event<br/><i>OrderRejected</i>"]
```

Read it like a conversation in a shop:

1. Someone asks: *"Reserve stock for order 42."* — a **command**.
2. The **command handler** passes it to the **aggregate** `Stock`, which owns the stock rules: it checks there is
   enough and changes its state.
3. The aggregate notes what happened: *"Stock reserved for order 42."* — a **domain event**.
4. The **process manager** `OrderFulfilling` hears that and decides what comes next: *"Charge the payment for
   order 42"* — another command — or, if something went wrong, tells other systems: *"Order 42 was rejected"* — an
   **integration event**.

## The building blocks

| Building block | In one sentence | You may know it as | Careful: it is *not* | In this library |
|---|---|---|---|---|
| **Value object** | A value with rules, compared by its value: an e-mail address, an amount of money. | A typed field | An entity — it has no id | `IntValue`, `StringValue`, `BoolValue` |
| **Aggregate** | An object with an identity that guards a business rule; it changes only through its own methods and records what happened. | Model, entity | SQL aggregation (`SUM`, `GROUP BY`) | `AggregateRoot`, `RecordsEvents` |
| **Domain event** | A fact that happened, named in the past tense: `OrderPlaced`. | An event of an event listener | A request — a fact cannot be refused | `DomainEvent` |
| **Command** | A request to do something, named as an order: `ReserveStock`. Exactly one handler carries it out. | A service call | A console command | `Command` |
| **Command handler** | Loads the aggregate, calls its method, saves it and passes on its events. | A service method | | `#[CommandHandler]` |
| **Integration event** | A fact published for *other* systems or teams. | A webhook, a message on a queue | A domain event — those stay inside your application | `IntegrationEvent` |
| **Process manager** | Hears domain events and decides the next commands; for a workflow with several steps it remembers how far it got. | A listener, a saga, a workflow, a state machine | A worker that does the work — it only decides | `ProcessManager` |
| **Policy** | The simplest process manager: *"whenever X happens, do Y"*. | An event listener | An authorization policy | A `ProcessManager` without steps |
| **Port** | An interface the building blocks rely on, such as "something that delivers commands". | An interface, a contract | | `CommandBus`, `EventBus`, `IntegrationEventBus`, `ProcessStore` |
| **Adapter** | Your implementation of a port: a Symfony Messenger bus, a database table. | Infrastructure | Part of this library — adapters live in your application | — |

<a id="glossary"></a>
## Glossary of process managers

For looking up while you work with process managers.

<a id="correlation"></a>**Correlation** — the business number that links an event to the process it belongs to, like a
case number on every letter: `orderId = 42`.

<a id="handler"></a>**Handler** — a method of a process manager that reacts to one kind of event, marked `#[Start]` or
`#[Step]`.

<a id="persistent"></a>**Persistent process** — a process that waits for an event of a later request (a bank transfer
days later), so it is stored in between.

<a id="process"></a>**Process** — one running case of a process manager, such as the fulfilment of order 42; one object.

<a id="release"></a>**Release** — handing over the commands and integration events a process decided, for the
application to deliver.

<a id="step"></a>**Step** — a handler that continues a process which has already started.

Next: [build your first process manager](process-managers/tutorial.md).
