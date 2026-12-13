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
#[Process]
final class OrderFulfilling
{
    public function __construct(private readonly ShippingRules $shippingRules)
    {
    }

    #[Start]
    public function onOrderPlaced(OrderPlaced $event): ReserveStock|Completion
    {
        if (!$this->shippingRules->canShip($event->orderId)) {
            return new Completion();
        }

        // ...
    }
}
```

Use services to *decide* — read data, check a rule. Never inject a command bus to *do* something: a command
dispatched by the handler itself is not part of the process. Return it instead.

<a id="correlate-later"></a>
## Correlate with a number learned later

The number later events carry may be unknown at the start: the transfer id exists only once the transfer has been
requested. Keep it in a property named like the property of the events that will carry it, and correlate the step by
that name:

```php
private ?string $transferId = null;

#[Step]
public function onBankTransferRequested(BankTransferRequested $event): void
{
    $this->transferId = $event->transferId;
}

#[Step(correlate: 'transferId')]
public function onBankTransferBooked(BankTransferBooked $event): SendOrderConfirmation
{
    // ...
}
```

Once a handler has set the property, the process is correlated with its value. A process can have several
correlations; each keeps its value once set. PHPStan reports such a property as *"never read, only written"* when
your code does not read it: the library reads it. Read it in your code, or ignore that report on the property.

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
#[Process] final class OrderConfirming { /* #[Start] onOrderPlaced(): SendOrderConfirmation */ }
#[Process] final class WarehouseNotifying { /* #[Start] onOrderPlaced(): NotifyWarehouse */ }
```

If the reactions belong together, decide both in one handler: yield them.

<a id="troubleshooting"></a>
## Troubleshooting

The error messages name the class, method or property involved.

| Symptom | Cause | Fix |
|---|---|---|
| *"…has not completed; last handled: …"* | A process with steps returned without a `Completion` on some branch, and nothing more can reach it. | Return a `Completion` on that branch. If the process waits for a later request, mark it `#[Persistent]` and correlate it. |
| *"…has steps, but no handler can complete it…"* | No handler names `Completion` in its return type. | Return a `Completion` from the handler that finishes the process, and declare it in its return type. |
| *"…must declare what it decides in its return type…"* | A handler has no return type, or one that is no decision (`array`, `mixed`, an event, a service). | Return a command or integration event class, `void` or `Completion`; to decide several messages, `yield` them and declare `iterable`. |
| A step never runs | The awaited event never happens, arrived before the start, or cannot find the process. | Check the command you returned really leads to that event. For an event from elsewhere or later, use `#[Step(correlate: ...)]`. |
| *"…received … while still executing …"* | The handler dispatched a command itself (an injected bus), and its event came back to the same process. | Return the command instead. |
| A subclass of an event never reaches a handler | Events are matched by their exact class. | Type the handler with the class the event really is, or handle the subclass in its own handler. |
| *"…decided …, which is no decision"* | A generator handler yielded a value that is no message, or returned a value. | Yield only messages. To complete the process as well, return a `Completion` from a handler that does not yield. |
| *"…carries no value there…"* | A test handed a correlated handler an event without a number. | In production such events are skipped; in a test, give the event a number. |
| *"…does not belong to it"* | A correlated event of another case reached this process. | In a test, use the number the process was correlated with. |
| *"…is not correlated by "…", the property its correlated steps use…"* | A persistent process waits without the case number its steps look for. | Correlate by that property with `#[Start(correlate: ...)]`, or set the process property of that name; check for a typo in either name. |
| *"…cannot be re-correlated with …"* | A property named like a correlation was changed to another value. | Keep that property as it was set; store a changed value in a property of another name. |
| *"…so its property $… correlates the process with its value, but it is promoted, readonly or static"* | A dependency or constant has the name of a correlation property. | Rename the property; a property of that name is the process's correlation. |
| The same order is processed twice | Its start event was delivered again after the process had completed. | Deduplicate redelivered messages in your transport: see [asynchronous messages](adapter.md#async). |
| *"…failed in …, so it cannot be stored"* | The adapter tried to store a process whose handler threw. | Let the exception propagate and roll back; the snapshot stored before stays valid. |
| *"…is already stored, and a new one would replace it"* | The event that starts the process arrived twice. | If your transport redelivers messages, catch `ProcessAlreadyStored` in the adapter and skip the duplicate. |
| *"…declares state property $… in two classes of its hierarchy"* | A persistent process and one of its parents each declare a state property of that name, and one of them is private, so they are two properties. | Rename one; to change an inherited default, make the parent's property protected and redeclare it. |
| *"…cannot be stored correlated with …: another stored process of that class already is"* | A correlation property was given a value another waiting process holds, e.g. a payment reference used for two orders. | Find where the value comes from; one value identifies one process. |
| *"…cannot be called while … is executing"* | A handler called `releaseMessages()` or `snapshot()` of its instance. | Only the application calls them, after `handle()`. |
| *"…has already started…"* / *"…has completed…"* / *"…failed in…"* | An instance was reused for a second case, or after it completed or failed. | One instance and one object per case: create both for every start. |
| *"…has not completed because it failed in…"* | A handler threw; the adapter caught it and went on. | Fix the original exception; discard the instance. |
| *"…must be a concrete class marked #[…Process] itself…"* | The class, or only its parent, lacks `#[Process]`. | Mark the concrete class; PHP does not inherit attributes. |
| *"…must be a public, non-static method"* | A handler is `protected`, `private` or `static`. | Make it `public`. |
| *"…is overridden by … without its #[Start] / #[Step] attribute…"* | A subclass overrides a handler, and PHP does not inherit attributes. | Repeat the attribute on the override. |
| `InvalidProcessDefinition` | The class breaks a rule of a process definition. | The message names the method or property and the rule; see the [reference](reference.md#rules). |
