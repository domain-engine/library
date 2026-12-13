<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process;

use DomainEngine\Library\Application\Command;
use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\AwaitingTransfer;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferBooked;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferRequested;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ConfirmingOrders;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\NotifyingCustomers;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderConfirming;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderEvent;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPaying;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderRejected;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PayingPrivately;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PaymentCharged;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderShipping;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\Reminding;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\RemindingByDefault;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\SendOrderConfirmation;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ShipmentNotice;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ShipOrder;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ShippingRules;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\WaitingForPayment;
use DomainEngine\Library\Workflow\Completion;
use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\InvalidProcessDefinition;
use DomainEngine\Library\Workflow\Process\ProcessDefinition;
use DomainEngine\Library\Workflow\Process\ProcessHandler;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The specification adapters read to subscribe and route events, and the rules it enforces.
 */
final class ProcessDefinitionTest extends TestCase
{
    #[Test]
    public function itListsTheHandlersInDeclarationOrder(): void
    {
        $definition = ProcessDefinition::of(OrderFulfilling::class);

        self::assertSame(
            ['onOrderPlaced', 'onStockReserved', 'onStockUnavailable', 'onPaymentCharged'],
            self::methods($definition->handlers()),
        );
        self::assertSame(
            ['onStockReserved', 'onStockUnavailable', 'onPaymentCharged'],
            self::methods($definition->steps()),
        );
        self::assertTrue($definition->hasSteps());
    }

    #[Test]
    public function itTellsWhichEventStartsTheProcess(): void
    {
        $definition = ProcessDefinition::of(OrderFulfilling::class);
        $start = $definition->handlerFor(new OrderPlaced('order-1', 1));
        $step = $definition->handlerFor(new StockReserved('order-1'));

        self::assertNotNull($start);
        self::assertNotNull($step);
        self::assertTrue($start->starts);
        self::assertFalse($step->starts);
    }

    #[Test]
    public function itTellsWhichHandlersMayCompleteTheProcessByTheirReturnType(): void
    {
        $definition = ProcessDefinition::of(OrderFulfilling::class);

        self::assertSame(
            ['onOrderPlaced', 'onStockUnavailable', 'onPaymentCharged'],
            self::methods(array_values(array_filter(
                $definition->handlers(),
                static fn (ProcessHandler $handler): bool => $handler->completes,
            ))),
        );
    }

    #[Test]
    public function itTellsWhichHandlersYieldTheirMessages(): void
    {
        $process = new #[Process] class () {
            #[Start]
            public function onOrderPlaced(OrderPlaced $event): Generator
            {
                yield new ReserveStock($event->orderId, $event->quantity);
            }

            #[Step]
            public function onStockReserved(StockReserved $event): Completion
            {
                return new Completion();
            }
        };
        $definition = ProcessDefinition::of($process::class);
        $start = $definition->handlerFor(new OrderPlaced('order-1', 1));
        $step = $definition->handlerFor(new StockReserved('order-1'));

        self::assertNotNull($start);
        self::assertNotNull($step);
        self::assertTrue($start->yields);
        self::assertFalse($start->completes);
        self::assertFalse($step->yields);
    }

    #[Test]
    public function aHandlerMayDecideAnyMessageItsReturnTypeNames(): void
    {
        $process = new #[Process] class () {
            #[Start]
            public function onOrderPlaced(OrderPlaced $event): ShipOrder|OrderRejected|null
            {
                if ($event->quantity < 1) {
                    return null;
                }

                if ($event->quantity > 10) {
                    return new OrderRejected($event->orderId);
                }

                return new ShipOrder($event->orderId);
            }

            #[Step]
            public function onStockReserved(StockReserved $event): ?Command
            {
                if ('' === $event->orderId) {
                    return null;
                }

                return new ShipOrder($event->orderId);
            }

            #[Step]
            public function onPaymentCharged(PaymentCharged $event): SendOrderConfirmation|Completion
            {
                if ('' === $event->orderId) {
                    return new Completion();
                }

                return new SendOrderConfirmation($event->orderId);
            }
        };

        self::assertCount(3, ProcessDefinition::of($process::class)->handlers());
    }

    #[Test]
    public function anEventTheProcessDoesNotDeclareHasNoHandler(): void
    {
        $definition = ProcessDefinition::of(OrderConfirming::class);

        self::assertNull($definition->handlerFor(new StockReserved('order-1')));
        self::assertFalse($definition->hasSteps());
    }

    #[Test]
    public function aCorrelatedHandlerReadsTheCorrelationFromItsEvent(): void
    {
        $step = ProcessDefinition::of(OrderPaying::class)->handlerFor(new PaymentCharged('order-1'));

        self::assertNotNull($step);
        self::assertSame('orderId', $step->correlatesBy);
        self::assertEquals(Correlation::of('orderId', 'order-1'), $step->correlationOf(new PaymentCharged('order-1')));
    }

    #[Test]
    public function anUncorrelatedHandlerCarriesNoCorrelation(): void
    {
        $step = ProcessDefinition::of(OrderFulfilling::class)->handlerFor(new StockReserved('order-1'));

        self::assertNotNull($step);
        self::assertNull($step->correlatesBy);
        self::assertNull($step->correlationOf(new StockReserved('order-1')));
    }

    #[Test]
    public function theProcessHoldsTheCorrelationsOfItsPropertiesNamedLikeOne(): void
    {
        $process = new PrepaidOrderShipping();
        $definition = ProcessDefinition::of(PrepaidOrderShipping::class);
        self::assertSame([], $definition->correlationsOf($process), 'empty and null values hold no correlation yet');

        $process->onOrderPlaced(new OrderPlaced('order-1', 1));

        self::assertEquals([Correlation::of('orderId', 'order-1')], $definition->correlationsOf($process));
    }

    #[Test]
    public function aCorrelatingPropertyMayBeDeclaredByAParent(): void
    {
        $process = new #[Process] class () extends AwaitingTransfer {
            #[Start]
            public function onBankTransferRequested(BankTransferRequested $event): void
            {
                $this->awaitTransfer($event->transferId);
            }

            #[Step(correlate: 'transferId')]
            public function onBankTransferBooked(BankTransferBooked $event): Completion
            {
                return new Completion();
            }
        };
        $definition = ProcessDefinition::of($process::class);

        $process->onBankTransferRequested(new BankTransferRequested('order-1', 'transfer-1'));

        self::assertEquals([Correlation::of('transferId', 'transfer-1')], $definition->correlationsOf($process));
    }

    #[Test]
    public function itTellsWhetherTheProcessIsPersistent(): void
    {
        $inheritingPersistence = new #[Process] class () extends WaitingForPayment {
            #[Start(correlate: 'orderId')]
            public function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'orderId')]
            public function onBankTransferReceived(BankTransferReceived $event): Completion
            {
                return new Completion();
            }
        };

        self::assertTrue(ProcessDefinition::of(PrepaidOrderFulfilling::class)->persistent);
        self::assertTrue(ProcessDefinition::of($inheritingPersistence::class)->persistent);
        self::assertFalse(ProcessDefinition::of(OrderPaying::class)->persistent);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidProcesses(): iterable
    {
        yield 'not a process' => [stdClass::class, 'must be a concrete class marked #[' . Process::class . '] itself'];

        yield 'not a class' => [DomainEvent::class, 'must be a concrete class marked'];

        yield 'abstract process' => [NotifyingCustomers::class, 'must be a concrete class marked'];

        yield 'handlers without #[Process]' => [
            (new class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'must be a concrete class marked',
        ];

        yield 'no start' => [
            (new #[Process] class () {
                #[Step]
                public function onStockReserved(StockReserved $event): Completion
                {
                    return new Completion();
                }
            })::class,
            'has no #[Start] handler',
        ];

        yield 'start and step on one method' => [
            (new #[Process] class () {
                #[Start]
                #[Step]
                public function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'is marked both #[Start] and #[Step]',
        ];

        yield 'protected handler' => [
            (new #[Process] class () {
                #[Start]
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'must be a public, non-static method',
        ];

        yield 'private handler' => [
            (new #[Process] class () {
                #[Start] // @phpstan-ignore method.unused (the private handler is the invalid definition under test)
                private function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'must be a public, non-static method',
        ];

        yield 'private handler in a parent class' => [
            (new #[Process] class () extends PayingPrivately {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'Handler ' . PayingPrivately::class . '::onBankTransferReceived() must be a public, non-static method',
        ];

        yield 'static handler' => [
            (new #[Process] class () {
                #[Start]
                public static function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'must be a public, non-static method',
        ];

        yield 'no parameter' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'two parameters' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event, StockReserved $other): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'scalar parameter' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(string $event): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'parameter that is not an event' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(stdClass $event): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'parameter typed with the event interface' => [
            (new #[Process] class () {
                #[Start]
                public function onAnyEvent(DomainEvent $event): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'parameter typed with an abstract event' => [
            (new #[Process] class () {
                #[Start]
                public function onAnyOrderEvent(OrderEvent $event): void
                {
                }
            })::class,
            'must take exactly one parameter typed with a concrete event class',
        ];

        yield 'union-typed parameter' => [
            (new #[Process] class () {
                #[Start]
                public function onAnyEvent(OrderPlaced|StockReserved $event): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'no return type' => [
            (new #[Process] class () {
                #[Start] // @phpstan-ignore missingType.return (the missing return type is under test)
                public function onOrderPlaced(OrderPlaced $event)
                {
                }
            })::class,
            'must declare what it decides in its return type',
        ];

        yield 'mixed return type' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): mixed
                {
                    return null;
                }
            })::class,
            'must declare what it decides in its return type',
        ];

        yield 'array of messages' => [
            (new #[Process] class () {
                /** @return list<ShipOrder> */
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): array
                {
                    return [new ShipOrder($event->orderId)];
                }
            })::class,
            'A handler deciding several messages yields them and returns iterable or Generator',
        ];

        yield 'iterable returned without yielding' => [
            (new #[Process] class () {
                /** @return iterable<ShipOrder> */
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): iterable
                {
                    return [new ShipOrder($event->orderId)];
                }
            })::class,
            'must declare what it decides in its return type',
        ];

        yield 'generator declared mixed' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): mixed
                {
                    yield new ShipOrder($event->orderId);
                }
            })::class,
            'must declare what it decides in its return type',
        ];

        yield 'class that is no message' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): stdClass
                {
                    return new stdClass();
                }
            })::class,
            'must declare what it decides in its return type',
        ];

        yield 'event that is no message' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): StockReserved
                {
                    return new StockReserved($event->orderId);
                }
            })::class,
            'must declare what it decides in its return type',
        ];

        yield 'message that is both a command and an integration event' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): ShipmentNotice
                {
                    return new ShipmentNotice($event->orderId);
                }
            })::class,
            'must declare what it decides in its return type',
        ];

        yield 'union with a type that is no decision' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): ShipOrder|string
                {
                    if ('' === $event->orderId) {
                        return '';
                    }

                    return new ShipOrder($event->orderId);
                }
            })::class,
            'must declare what it decides in its return type',
        ];

        yield 'steps without a handler that completes' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): ReserveStock
                {
                    return new ReserveStock($event->orderId, $event->quantity);
                }

                #[Step]
                public function onStockReserved(StockReserved $event): ShipOrder
                {
                    return new ShipOrder($event->orderId);
                }
            })::class,
            'has steps, but no handler can complete it: none names ' . Completion::class . ' in its return type',
        ];

        yield 'one event started on twice' => [
            (new #[Process] class () {
                #[Start]
                public function confirmOrder(OrderPlaced $event): void
                {
                }

                #[Start]
                public function notifyWarehouse(OrderPlaced $event): void
                {
                }
            })::class,
            'handles ' . OrderPlaced::class . ' in both confirmOrder() and notifyWarehouse()',
        ];

        yield 'one event continued on twice' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): void
                {
                }

                #[Step]
                public function chargePayment(StockReserved $event): Completion
                {
                    return new Completion();
                }

                #[Step]
                public function shipOrder(StockReserved $event): Completion
                {
                    return new Completion();
                }
            })::class,
            'handles ' . StockReserved::class . ' in both chargePayment() and shipOrder()',
        ];

        yield 'one event both starting and continuing' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): void
                {
                }

                #[Step]
                public function onAnotherOrderPlaced(OrderPlaced $event): Completion
                {
                    return new Completion();
                }
            })::class,
            'handles ' . OrderPlaced::class . ' in both onOrderPlaced() and onAnotherOrderPlaced()',
        ];

        yield 'start correlated by a missing property' => [
            (new #[Process] class () {
                #[Start(correlate: 'customerId')]
                public function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'correlates by "customerId", but ' . OrderPlaced::class . ' has no public property of that name',
        ];

        yield 'correlating property that is a dependency' => [
            (new #[Process] class ('order-1') {
                public function __construct(
                    private readonly string $orderId, // @phpstan-ignore property.onlyWritten (its name is the invalid definition under test)
                ) {
                }

                #[Start(correlate: 'orderId')]
                public function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'correlates by "orderId", so its property $orderId correlates the process with its value, but it is promoted, readonly or static',
        ];

        yield 'persistent process without correlated step' => [
            (new #[Process(), Persistent] class () {
                #[Start(correlate: 'orderId')]
                public function onOrderPlaced(OrderPlaced $event): void
                {
                }

                #[Step]
                public function onStockReserved(StockReserved $event): Completion
                {
                    return new Completion();
                }
            })::class,
            'has no #[Step(correlate: ...)], so no event could find a stored instance again',
        ];

        yield 'persistent state without default value' => [
            (new #[Process(), Persistent] class () {
                private string $orderId;

                #[Start(correlate: 'orderId')]
                public function onOrderPlaced(OrderPlaced $event): void
                {
                    $this->orderId = $event->orderId;
                }

                #[Step(correlate: 'orderId')]
                public function onBankTransferReceived(BankTransferReceived $event): Completion
                {
                    return new Completion(new ShipOrder($this->orderId));
                }
            })::class,
            'State property $orderId of persistent process',
        ];

        yield 'persistent dependency assigned in the constructor body' => [
            (new #[Process(), Persistent] class (new ShippingRules()) {
                private ShippingRules $shippingRules;

                public function __construct(ShippingRules $shippingRules)
                {
                    $this->shippingRules = $shippingRules;
                }

                #[Start(correlate: 'orderId')]
                public function onOrderPlaced(OrderPlaced $event): ?Completion
                {
                    if (!$this->shippingRules->canShip($event->orderId)) {
                        return new Completion();
                    }

                    return null;
                }

                #[Step(correlate: 'orderId')]
                public function onBankTransferReceived(BankTransferReceived $event): Completion
                {
                    return new Completion();
                }
            })::class,
            'If it is a dependency, promote it in the constructor or make it readonly',
        ];

        yield 'persistent state declared twice in the hierarchy' => [
            (new #[Process(), Persistent] class () extends Reminding {
                private int $reminders = 0; // @phpstan-ignore property.onlyWritten (the duplicate name is the invalid definition under test)

                #[Start(correlate: 'orderId')]
                public function onOrderPlaced(OrderPlaced $event): void
                {
                    $this->reminders = 1;
                }

                #[Step(correlate: 'orderId')]
                public function onBankTransferReceived(BankTransferReceived $event): Completion
                {
                    return new Completion();
                }
            })::class,
            'declares state property $reminders in two classes of its hierarchy',
        ];

        yield 'step correlated by a missing property' => [
            (new #[Process] class () {
                #[Start]
                public function onOrderPlaced(OrderPlaced $event): void
                {
                }

                #[Step(correlate: 'quantity')]
                public function onStockReserved(StockReserved $event): Completion
                {
                    return new Completion();
                }
            })::class,
            'correlates by "quantity", but ' . StockReserved::class . ' has no public property of that name',
        ];

        yield 'handler overridden without its attribute' => [
            (new #[Process] class () extends ConfirmingOrders {
                public function onOrderPlaced(OrderPlaced $event): SendOrderConfirmation
                {
                    return new SendOrderConfirmation($event->orderId);
                }
            })::class,
            'Handler ' . ConfirmingOrders::class . '::onOrderPlaced() is overridden by',
        ];
    }

    #[Test]
    public function anOverriddenHandlerKeepsHandlingItsEventWhenTheOverrideRepeatsTheAttribute(): void
    {
        $overriding = new #[Process] class () extends ConfirmingOrders {
            #[Start]
            public function onOrderPlaced(OrderPlaced $event): SendOrderConfirmation
            {
                return new SendOrderConfirmation('confirmed-' . $event->orderId);
            }
        };

        $handler = ProcessDefinition::of($overriding::class)->handlerFor(new OrderPlaced('order-1', 1));

        self::assertNotNull($handler);
        self::assertTrue($handler->starts);
    }

    #[Test]
    public function aSubclassInheritsTheHandlersOfItsParent(): void
    {
        $inheriting = new #[Process] class () extends ConfirmingOrders {
        };

        self::assertSame(['onOrderPlaced'], self::methods(ProcessDefinition::of($inheriting::class)->handlers()));
    }

    #[Test]
    public function aSubclassMayRedeclareInheritedStateToChangeItsDefault(): void
    {
        $process = new #[Process(), Persistent] class () extends RemindingByDefault {
            protected int $maxReminders = 5;

            #[Start(correlate: 'orderId')]
            public function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'orderId')]
            public function onBankTransferReceived(BankTransferReceived $event): Completion
            {
                return new Completion();
            }
        };

        self::assertSame(['maxReminders' => 5], ProcessDefinition::of($process::class)->stateOf($process));
    }

    #[Test]
    public function aHandlerFindsItsEventWhateverTheCaseOfItsParameterType(): void
    {
        $event = new OrderPlaced('order-1', 1); // loaded first: the autoloader cannot find a class by its miscased name
        $process = new #[Process] class () {
            #[Start]
            public function onOrderPlaced(\DomainEngine\Library\Tests\Workflow\Process\Fixture\orderplaced $event): void // @phpstan-ignore class.nameCase (the case mismatch is under test)
            {
            }
        };

        $handler = ProcessDefinition::of($process::class)->handlerFor($event);

        self::assertNotNull($handler);
        self::assertSame(OrderPlaced::class, $handler->eventClass);
    }

    #[Test]
    #[DataProvider('invalidProcesses')]
    public function anInvalidProcessIsRejectedWithAnExplanation(string $class, string $explanation): void
    {
        $this->expectException(InvalidProcessDefinition::class);
        $this->expectExceptionMessage($explanation);

        ProcessDefinition::of($class);
    }

    /**
     * @param list<ProcessHandler> $handlers
     * @return list<string>
     */
    private static function methods(array $handlers): array
    {
        return array_map(static fn (ProcessHandler $handler): string => $handler->method, $handlers);
    }
}
