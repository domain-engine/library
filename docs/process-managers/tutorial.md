# Tutorial: your first process manager

In about twenty minutes you build the order workflow of a small online shop, one idea at a time, testing each stage
with PHPUnit. No Domain-Driven Design knowledge needed: new terms are explained where they appear, and
[Concepts](../concepts.md) has them all.

What you build:

1. When an order is placed, confirm it to the customer.
2. Reserve the stock, charge the payment, ship the order.
3. If there is no stock, cancel the order and tell other systems.
4. For prepaid orders, wait — maybe for days — until the bank transfer arrives.

Every PHP block is taken from the library's test suite (`tests/Workflow/Process/`), so it is known to work.

## The messages of the shop

A process manager listens to **events** and answers with **commands**. Both are small, read-only classes:

```php
final readonly class OrderPlaced implements DomainEvent
{
    public function __construct(
        public string $orderId,
        public int $quantity,
    ) {
    }
}
```

```php
final readonly class ReserveStock implements Command
{
    public function __construct(
        public string $orderId,
        public int $quantity,
    ) {
    }
}
```

The shop has a few more, all built the same way:

| Events (what happened) | Commands (what should happen) |
|---|---|
| `OrderPlaced`, `StockReserved`, `StockUnavailable`, `PaymentCharged`, `BankTransferReceived` | `SendOrderConfirmation`, `ReserveStock`, `ChargePayment`, `ShipOrder`, `CancelOrder`, `RequestBankTransfer` |

Other parts of the application carry out the commands — whatever handles `ReserveStock` records `StockReserved` or
`StockUnavailable`. Our process managers only decide *what should happen next*.

## Step 1 — React to an event

*"Whenever an order is placed, send the customer a confirmation."*

```php
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Start;
#[Process]
final class OrderConfirming
{
    #[Start]
    public function onOrderPlaced(OrderPlaced $event): SendOrderConfirmation
    {
        return new SendOrderConfirmation($event->orderId);
    }
}
```

- `#[Process]` marks the class as a process manager. It extends nothing: it is a plain class.
- `#[Start]` marks the method that reacts to events of exactly its parameter's class, here `OrderPlaced`.
- The handler **returns** its decision. It sends nothing itself: the application delivers the command afterwards.
  The return type says what the handler can decide.

Because the handler is a plain method, test it by calling it:

```php
$process = new OrderConfirming();

self::assertEquals(new SendOrderConfirmation('order-1'), $process->onOrderPlaced(new OrderPlaced('order-1', 1)));
```

In the application, a `ProcessInstance` runs the object: it delivers events with `handle()` and hands over the
decisions with `releaseMessages()`. A test can drive it the same way:

```php
$process = ProcessInstance::of(new OrderConfirming());

$process->handle(new OrderPlaced('order-1', 1));

self::assertEquals([new SendOrderConfirmation('order-1')], $process->releaseMessages());
self::assertTrue($process->hasCompleted());
```

**What you learned:** a handler decides by what it returns, so a test simply calls it. A single reaction like this
is a **policy**: with nothing to wait for, it completes right after reacting.

## Step 2 — Several steps

*"Reserve the stock; when it is reserved, charge the payment; when it is paid, ship the order."*

```php
use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
#[Process]
final class OrderFulfilling
{
    private string $orderId = '';

    #[Start]
    public function onOrderPlaced(OrderPlaced $event): ReserveStock|Completion
    {
        if ($event->quantity < 1) {
            return new Completion();
        }

        $this->orderId = $event->orderId;

        return new ReserveStock($event->orderId, $event->quantity);
    }

    #[Step]
    public function onStockReserved(StockReserved $event): ChargePayment
    {
        return new ChargePayment($this->orderId);
    }

    // ...

    #[Step]
    public function onPaymentCharged(PaymentCharged $event): Completion
    {
        return new Completion(new ShipOrder($this->orderId));
    }
}
```

Three new things:

- **`#[Step]`** continues a process that has already started. `StockReserved` answers the `ReserveStock` this
  process sent, so it comes back to the same object.
- **Properties remember.** One object handles one order from start to end, so `$orderId` keeps what an earlier step
  learned.
- **`Completion`** says the process is done — after shipping, with the last command inside it, or at the start when
  there is nothing to fulfil. A process with steps could always wait for one more event, so a handler returns a
  `Completion` when it is finished. `ReserveStock|Completion` reads as *"reserves the stock, or is done"*.

Test it step by step:

```php
$process = ProcessInstance::of(new OrderFulfilling());
$process->handle(new OrderPlaced('order-1', 2));
$process->releaseMessages();

$process->handle(new StockReserved('order-1'));
self::assertEquals([new ChargePayment('order-1')], $process->releaseMessages());
self::assertFalse($process->hasCompleted());

$process->handle(new PaymentCharged('order-1'));
self::assertEquals([new ShipOrder('order-1')], $process->releaseMessages());
self::assertTrue($process->hasCompleted());
```

If no handler of a process with steps names `Completion` in its return type, the library refuses the class straight
away. If one branch forgets it — `onPaymentCharged` returning only `ShipOrder`, say — the application stops with an
explanation once nothing can reach the process any more:

```text
Process App\OrderFulfilling has not completed; last handled: onPaymentCharged(PaymentCharged).
Steps it can still take: onStockReserved(StockReserved), onStockUnavailable(StockUnavailable), onPaymentCharged(PaymentCharged).
Return a Completion on every branch that finishes the process, including early returns, or mark the process #[Persistent] if it waits for a later event.
```

**What you learned:** a process with steps reads top to bottom like its workflow — what starts it, what follows,
when it is done — and each signature says what that handler can decide.

## Step 3 — When something goes wrong

*"If there is no stock, cancel the order, and let other systems know it was rejected."*

Add one more step to `OrderFulfilling`:

```php
#[Step]
public function onStockUnavailable(StockUnavailable $event): Completion
{
    return new Completion(new CancelOrder($this->orderId), new OrderRejected($this->orderId));
}
```

`OrderRejected` is an **integration event** — news for systems outside your application, such as accounting. A
handler returns it like a command. Commands and integration events are released together, in the order decided:

```php
$process = ProcessInstance::of(new OrderFulfilling());
$process->handle(new OrderPlaced('order-1', 2));
$process->releaseMessages();

$process->handle(new StockUnavailable('order-1'));

self::assertEquals(
    [new CancelOrder('order-1'), new OrderRejected('order-1')],
    $process->releaseMessages(),
);
self::assertTrue($process->hasCompleted());
```

A handler that decides several messages and does *not* complete yields them, one by one, from a generator:

```php
/** @return iterable<SendOrderConfirmation|ChargePayment|ReserveStock> */
#[Start]
public function onOrderPlaced(OrderPlaced $event): iterable
{
    yield new SendOrderConfirmation($event->orderId);

    if ($event->quantity > 10) {
        yield new ChargePayment($event->orderId); // a large order is paid before its stock is reserved
    }

    yield new ReserveStock($event->orderId, $event->quantity);
}
```

**What you learned:** a failure is one more step — decided, tested and completed like the others.

## Step 4 — Wait for the bank

*"A prepaid order waits for the bank transfer — maybe for days — and then reserves the stock."*

So far every step answered the process's own command, within the same request. The bank transfer arrives in a
**later request**, sent by the bank, not caused by us. Two things change:

- The process must be kept while it waits: mark it **`#[Persistent]`**.
- The transfer must say which order it belongs to, like a case number on a letter. That is a **correlation**:
  `correlate: 'orderId'` means *"events with the same `orderId` belong to this process"*.

```php
use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
#[Process]
#[Persistent]
final class PrepaidOrderFulfilling
{
    private string $orderId = '';

    private int $quantity = 0;

    #[Start(correlate: 'orderId')]
    public function onOrderPlaced(OrderPlaced $event): RequestBankTransfer
    {
        $this->orderId = $event->orderId;
        $this->quantity = $event->quantity;

        return new RequestBankTransfer($event->orderId);
    }

    #[Step(correlate: 'orderId')]
    public function onBankTransferReceived(BankTransferReceived $event): Completion
    {
        return new Completion(new ReserveStock($this->orderId, $this->quantity));
    }
}
```

The class has no saving or loading code: the library captures and restores its properties, and your application
stores them — in a database table, for example:

```mermaid
sequenceDiagram
    participant R1 as Request: order placed
    participant P as PrepaidOrderFulfilling
    participant S as Process store
    participant R2 as Request, days later: bank transfer
    R1->>P: OrderPlaced (orderId 42, quantity 2)
    P-->>R1: RequestBankTransfer (42)
    P->>S: waits, found by orderId = 42
    R2->>S: BankTransferReceived (orderId 42)
    S->>P: the waiting process of order 42, on a new object
    P-->>R2: ReserveStock (42, 2)
```

Test it the same way, storing the process in between as the store would:

```php
$process = ProcessInstance::of(new PrepaidOrderFulfilling());
$process->handle(new OrderPlaced('order-1', 2));
self::assertEquals([new RequestBankTransfer('order-1')], $process->releaseMessages());

$stored = unserialize(serialize($process->snapshot()));
self::assertInstanceOf(ProcessSnapshot::class, $stored);

$daysLater = ProcessInstance::restored(new PrepaidOrderFulfilling(), $stored);
$daysLater->handle(new BankTransferReceived('order-1'));

self::assertEquals([new ReserveStock('order-1', 2)], $daysLater->releaseMessages());
self::assertTrue($daysLater->hasCompleted());
```

The quantity is not on the transfer, yet `ReserveStock` gets `2`: the process remembered it across requests.

**What you learned:** waiting across requests costs one attribute and one correlation; handlers and tests stay
the same.

## Where next

- How it works and why: [how process managers work](explanation.md).
- Tasks and errors you will meet soon: [how-to recipes and troubleshooting](how-to.md).
- Every attribute, return type and rule: [reference](reference.md).
- Connecting process managers to your framework, once per application: [driving process managers](adapter.md).
