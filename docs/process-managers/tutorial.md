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
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
final class OrderConfirming extends ProcessManager
{
    #[Start]
    protected function onOrderPlaced(OrderPlaced $event): void
    {
        $this->send(new SendOrderConfirmation($event->orderId));
    }
}
```

- `#[Start]` marks the method that reacts to events of exactly its parameter's class, here `OrderPlaced`.
- `send()` does not send yet: it *records* the decision, and the application delivers it afterwards.

Test it — deliver the event with `handle()`, take the recorded commands with `releaseMessages()`:

```php
$process = new OrderConfirming();

$process->handle(new OrderPlaced('order-1', 1));

self::assertEquals([new SendOrderConfirmation('order-1')], $process->releaseMessages());
self::assertTrue($process->hasEnded());
```

**What you learned:** a test drives a process manager with `handle()` and checks its decisions with
`releaseMessages()`. A single reaction like this is a **policy**: with nothing to wait for, it ends right after
reacting.

## Step 2 — Several steps

*"Reserve the stock; when it is reserved, charge the payment; when it is paid, ship the order."*

```php
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
final class OrderFulfilling extends ProcessManager
{
    private string $orderId = '';

    #[Start]
    protected function onOrderPlaced(OrderPlaced $event): void
    {
        if ($event->quantity < 1) {
            $this->end();

            return;
        }

        $this->orderId = $event->orderId;
        $this->send(new ReserveStock($event->orderId, $event->quantity));
    }

    #[Step]
    protected function onStockReserved(StockReserved $event): void
    {
        $this->send(new ChargePayment($this->orderId));
    }

    // ...

    #[Step]
    protected function onPaymentCharged(PaymentCharged $event): void
    {
        $this->send(new ShipOrder($this->orderId));
        $this->end();
    }
}
```

Three new things:

- **`#[Step]`** continues a process that has already started. `StockReserved` answers the `ReserveStock` this
  process sent, so it comes back to the same object.
- **Properties remember.** One object handles one order from start to end, so `$orderId` keeps what an earlier step
  learned.
- **`end()`** says the process is done — after shipping, or at the start when there is nothing to fulfil. A process
  with steps could always wait for one more event, so it must say when it is finished.

Test it step by step:

```php
$process = new OrderFulfilling();
$process->handle(new OrderPlaced('order-1', 2));
$process->releaseMessages();

$process->handle(new StockReserved('order-1'));
self::assertEquals([new ChargePayment('order-1')], $process->releaseMessages());
self::assertFalse($process->hasEnded());

$process->handle(new PaymentCharged('order-1'));
self::assertEquals([new ShipOrder('order-1')], $process->releaseMessages());
self::assertTrue($process->hasEnded());
```

Forget `end()` in `onPaymentCharged`, and once nothing can reach the process any more, the application stops with an
explanation:

```text
Process App\OrderFulfilling has not ended; last handled: onPaymentCharged(PaymentCharged).
Steps it can still take: onStockReserved(StockReserved), onStockUnavailable(StockUnavailable), onPaymentCharged(PaymentCharged).
Call end() on every branch that finishes the process, including early returns, or mark the process #[Persistent] if it waits for a later event.
```

**What you learned:** a process with steps reads top to bottom like its workflow — what starts it, what follows,
when it is done.

## Step 3 — When something goes wrong

*"If there is no stock, cancel the order, and let other systems know it was rejected."*

Add one more step to `OrderFulfilling`:

```php
#[Step]
protected function onStockUnavailable(StockUnavailable $event): void
{
    $this->send(new CancelOrder($this->orderId));
    $this->publish(new OrderRejected($this->orderId));
    $this->end();
}
```

`publish()` records an **integration event** — news for systems outside your application, such as accounting.
Commands and integration events are released together, in the order decided:

```php
$process = new OrderFulfilling();
$process->handle(new OrderPlaced('order-1', 2));
$process->releaseMessages();

$process->handle(new StockUnavailable('order-1'));

self::assertEquals(
    [new CancelOrder('order-1'), new OrderRejected('order-1')],
    $process->releaseMessages(),
);
self::assertTrue($process->hasEnded());
```

**What you learned:** a failure is one more step — decided, tested and ended like the others.

## Step 4 — Wait for the bank

*"A prepaid order waits for the bank transfer — maybe for days — and then reserves the stock."*

So far every step answered the process's own command, within the same request. The bank transfer arrives in a
**later request**, sent by the bank, not caused by us. Two things change:

- The process must be kept while it waits: mark it **`#[Persistent]`**.
- The transfer must say which order it belongs to, like a case number on a letter. That is a **correlation**:
  `correlate: 'orderId'` means *"events with the same `orderId` belong to this process"*.

```php
use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
#[Persistent]
final class PrepaidOrderFulfilling extends ProcessManager
{
    private string $orderId = '';

    private int $quantity = 0;

    #[Start(correlate: 'orderId')]
    protected function onOrderPlaced(OrderPlaced $event): void
    {
        $this->orderId = $event->orderId;
        $this->quantity = $event->quantity;
        $this->send(new RequestBankTransfer($event->orderId));
    }

    #[Step(correlate: 'orderId')]
    protected function onBankTransferReceived(BankTransferReceived $event): void
    {
        $this->send(new ReserveStock($this->orderId, $this->quantity));
        $this->end();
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
$process = new PrepaidOrderFulfilling();
$process->handle(new OrderPlaced('order-1', 2));
self::assertEquals([new RequestBankTransfer('order-1')], $process->releaseMessages());

$stored = unserialize(serialize($process->snapshot()));
self::assertInstanceOf(ProcessSnapshot::class, $stored);

$daysLater = new PrepaidOrderFulfilling();
$daysLater->restore($stored);
$daysLater->handle(new BankTransferReceived('order-1'));

self::assertEquals([new ReserveStock('order-1', 2)], $daysLater->releaseMessages());
self::assertTrue($daysLater->hasEnded());
```

The quantity is not on the transfer, yet `ReserveStock` gets `2`: the process remembered it across requests.

**What you learned:** waiting across requests costs one attribute and one correlation; handlers and tests stay
the same.

## Where next

- How it works and why: [how process managers work](explanation.md).
- Tasks and errors you will meet soon: [how-to recipes and troubleshooting](how-to.md).
- Every attribute, method and rule: [reference](reference.md).
- Connecting process managers to your framework, once per application: [driving process managers](adapter.md).
