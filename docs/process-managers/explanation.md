# How process managers work

The mental model behind the [tutorial](tutorial.md). Exact rules: [reference](reference.md).

## The problem they solve

Without a process manager, a workflow usually lives in one service method:

```php
public function placeOrder(Order $order): void
{
    $this->stock->reserve($order);      // another part of the system
    $this->payments->charge($order);    // another part of the system
    $this->shipping->ship($order);      // another part of the system
}
```

It looks simple, but it ties three parts of the business into one transaction and one class, it cannot pause when a
step takes days, and every new branch ("no stock? cancel and notify accounting") makes it longer.

A process manager splits the workflow at its natural seams: each part of the system does its own job and announces
what happened; the process manager connects each announcement to the next request.

## Think of a case worker

A process manager behaves like a case worker with a checklist:

- A letter arrives (an event). The worker opens a new case or finds the existing one.
- They note what they learned (properties) and hand back requests to other departments (a returned command) or
  notices to the outside world (a returned integration event).
- The mail goes to the out-tray; someone else posts it (releasing).
- When the checklist is done, they close the case (a returned `Completion`).

The *class* is the checklist; each *object* is one case — the fulfilment of order 42. The out-tray and the case's
status — open, closed, failed — belong to the office, not to the worker: a `ProcessInstance` keeps them around the
object.

## Lifecycle of one case

```mermaid
stateDiagram-v2
    [*] --> NotStarted
    NotStarted --> Running: #[Start] handler
    Running --> Running: #[Step] handler
    Running --> Completed: a Completion, or after the start handler of a policy
    NotStarted --> Failed: a handler throws
    Running --> Failed: a handler throws
    Completed --> [*]
    Failed --> [*]
```

A failed instance refuses further events: its object's properties may be half-changed, so continuing would be
guesswork. Your transaction rolls back as usual.

## Why handlers return their decisions

A handler returns what it decides instead of sending it, the same way an aggregate records domain events instead of
dispatching them. The instance only records what comes back. That gives four things:

- **Signatures that tell the workflow:** `ReserveStock|Completion` says what a handler can do before you read its
  body, and the library refuses a process that can never complete before it runs.
- **All-or-nothing handlers:** if a handler throws, none of its decisions leave.
- **Plain unit tests:** no bus, database or framework — call the handler and compare what it returns.
- **Safe delivery later:** an application that sends messages through a queue can store them in the same transaction
  as the process.

## How an event finds its case

| | It works like | Declare it with | Use it when |
|---|---|---|---|
| **The answer to my own request** | You only get replies to letters you sent. | `#[Step]` | The event results from a command this process sent, in the same request. |
| **The case number** | Every letter carries the order number. | `#[Step(correlate: 'orderId')]` | The event comes from elsewhere or later — a bank, a user, another system. |

A process gets its case number — its correlation — from its start event (`#[Start(correlate: 'orderId')]`) or once
it learns it and keeps it in a property of the same name (`$this->transferId = $event->transferId`). An event without
a number, such as a bank transfer without an order reference, belongs to no case and is ignored.

## Waiting across requests

Between two requests, a persistent process lives in a **process store** as a *snapshot*: its class, its correlations
and its properties. When an event with its case number arrives, the application restores the snapshot into a new
object. If the event that starts a process arrives twice, the store refuses the second process instead of replacing
the waiting one.

Because properties are stored by name, a new version of the class can meet cases stored by an older one — see
[change a persistent process safely](how-to.md#change-persistent).

## What is yours and what is the library's

| The library | Your application |
|---|---|
| `ProcessInstance`, the rules and their error messages | Delivering events to process instances and dispatching what they release |
| The attributes `#[Process]`, `#[Start]`, `#[Step]`, `#[Persistent]` and `Completion` | Creating the objects (dependency injection) |
| The interfaces `CommandBus`, `IntegrationEventBus`, `ProcessStore` | Implementing them: a message bus, a database table |

The application part is written once: [driving process managers](adapter.md).

## When not to use a process manager

- **The rule protects one object's data** ("an order cannot be shipped twice"): put it in that aggregate.
- **One command does everything needed:** a command handler is enough.
- **You only need to read data:** use a query or a read model.
