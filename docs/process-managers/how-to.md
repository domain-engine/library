# How-to recipes

Short answers for tasks you meet after the [tutorial](tutorial.md). Exact rules: [reference](reference.md).

- [Use a service in a process manager](#use-a-service)
- [Correlate with a number learned later](#correlate-later)
- [Change a persistent process safely](#change-persistent)
- [React to the same event in two unrelated ways](#two-reactions)
- [Troubleshooting](#troubleshooting)

<a id="use-a-service"></a>
## Use a service in a process manager

Inject it through the constructor as a promoted (or `readonly`) property. Those are dependencies, never stored with a
persistent process.

```php
final class OrderFulfilling extends ProcessManager
{
    public function __construct(private readonly ShippingRules $shippingRules)
    {
    }

    #[Start]
    protected function onOrderPlaced(OrderPlaced $event): void
    {
        if (!$this->shippingRules->canShip($event->orderId)) {
            $this->end();

            return;
        }

        // ...
    }
}
```

Use services to *decide* — read data, check a rule. Never inject a command bus to *do* something: a command dispatched
around `send()` is not part of the process.

<a id="correlate-later"></a>
## Correlate with a number learned later

The number later events carry may be unknown at the start: the transfer id exists only once the transfer has been
requested. Correlate when you learn it, and correlate the step by that property:

```php
#[Step]
protected function onBankTransferRequested(BankTransferRequested $event): void
{
    $this->correlate('transferId', $event->transferId);
}

#[Step(correlate: 'transferId')]
protected function onBankTransferReceived(BankTransferReceived $event): void
{
    // ...
}
```

The name is the property of the events that will carry the number. A process can have several correlations.

<a id="change-persistent"></a>
## Change a persistent process safely

Stored processes may meet a new version of the class after a deploy.

- **Add a property:** give it a default. Stored processes continue with the default.
- **Remove a property:** stored values for it are ignored.
- **Rename or retype a property:** write a data migration for the stored processes, or keep the old property until no
  stored process uses it.
- **Remove a step** that stored processes are waiting for: their event will find no handler. Let them finish first.

<a id="two-reactions"></a>
## React to the same event in two unrelated ways

A process manager handles each event class in one method. Two unrelated reactions — confirming the order and
notifying the warehouse — are two policies with their own names:

```php
final class OrderConfirming extends ProcessManager { /* #[Start] onOrderPlaced: SendOrderConfirmation */ }
final class WarehouseNotifying extends ProcessManager { /* #[Start] onOrderPlaced: NotifyWarehouse */ }
```

If the reactions belong together, do both in one handler.

<a id="troubleshooting"></a>
## Troubleshooting

The error messages name the class, method or property involved.

| Symptom | Cause | Fix |
|---|---|---|
| *"…has not ended; last handled: …"* | A process with steps returned without `end()` on some branch, and nothing more can reach it. | Call `end()` on that branch. If the process waits for a later request, mark it `#[Persistent]` and correlate it. |
| A step never runs | The awaited event never happens, arrived before the start, or cannot find the process. | Check the command you sent really leads to that event. For an event from elsewhere or later, use `#[Step(correlate: ...)]`. |
| *"…received … while still executing …"* | The handler dispatched a command itself (an injected bus), and its event came back to the same process. | Use `send()` instead. |
| A subclass of an event never reaches a handler | Events are matched by their exact class. | Type the handler with the class the event really is, or handle the subclass in its own handler. |
| *"…can only be called while a #[Start] or #[Step] handler is executing"* | `send()`, `publish()`, `end()` or `correlate()` was called from a constructor or a helper called from outside. | Decide only inside handlers. |
| *"…carries no value there…"* | A test handed a correlated handler an event without a number. | In production such events are skipped; in a test, give the event a number. |
| *"…does not belong to it"* | A correlated event of another case reached this process. | In a test, use the number the process was correlated with. |
| *"…is not correlated by "…", the property its correlated steps use…"* | A persistent process waits without the case number its steps look for. | Correlate by that property with `#[Start(correlate: ...)]` or `correlate()`; check for a typo. |
| The same order is processed twice | Its start event was delivered again after the process had ended. | Deduplicate redelivered messages in your transport: see [asynchronous messages](adapter.md#async). |
| *"…failed in …, so it cannot be stored"* | The adapter tried to store a process whose handler threw. | Let the exception propagate and roll back; the snapshot stored before stays valid. |
| *"…is already stored, and a new one would replace it"* | The event that starts the process arrived twice. | If your transport redelivers messages, catch `ProcessAlreadyStored` in the adapter and skip the duplicate. |
| *"…declares state property $… in two classes of its hierarchy"* | A persistent process and one of its parents each declare a state property of that name, and one of them is private, so they are two properties. | Rename one; to change an inherited default, make the parent's property protected and redeclare it. |
| *"…cannot be stored correlated with …: another stored process of that class already is"* | `correlate()` was given a value another waiting process holds, e.g. a payment reference used for two orders. | Find where the value comes from; one value identifies one process. |
| *"…cannot be called while … is executing"* | A handler called `releaseMessages()` or `snapshot()`. | Only the application calls them, after `handle()`. |
| *"…has already started…"* / *"…has ended…"* / *"…failed in…"* | An object was reused for a second case, or after it ended or failed. | One object per case: create a new one for every start. |
| *"…has not ended because it failed in…"* | A handler, or `restore()`, threw; the adapter caught it and went on. | Fix the original exception; discard the object. |
| *"…is overridden by … without its #[Start] / #[Step] attribute…"* | A subclass overrides a handler, and PHP does not inherit attributes. | Repeat the attribute on the override. |
| `InvalidProcessDefinition` | The class breaks a rule of a process definition. | The message names the method or property and the rule; see the [reference](reference.md#rules). |
