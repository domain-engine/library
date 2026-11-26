<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process;

use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ConfirmingOrders;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderConfirming;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderEvent;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPaying;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PayingPrivately;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PaymentCharged;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\Reminding;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\RemindingByDefault;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ShipOrder;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ShippingRules;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\WaitingForPayment;
use DomainEngine\Library\Workflow\Persistent;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\InvalidProcessDefinition;
use DomainEngine\Library\Workflow\Process\ProcessDefinition;
use DomainEngine\Library\Workflow\Process\ProcessHandler;
use DomainEngine\Library\Workflow\Process\ProcessManager;
use DomainEngine\Library\Workflow\Start;
use DomainEngine\Library\Workflow\Step;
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
    public function itTellsWhetherTheProcessIsPersistent(): void
    {
        $inheritingPersistence = new class () extends WaitingForPayment {
            #[Start(correlate: 'orderId')]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'orderId')]
            protected function onBankTransferReceived(BankTransferReceived $event): void
            {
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
        yield 'not a process manager' => [stdClass::class, 'must be a concrete class extending'];

        yield 'abstract process manager' => [ProcessManager::class, 'must be a concrete class extending'];

        yield 'no start' => [
            (new class () extends ProcessManager {
                #[Step]
                protected function onStockReserved(StockReserved $event): void
                {
                }
            })::class,
            'has no #[Start] handler',
        ];

        yield 'start and step on one method' => [
            (new class () extends ProcessManager {
                #[Start]
                #[Step]
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'is marked both #[Start] and #[Step]',
        ];

        yield 'private handler' => [
            (new class () extends ProcessManager {
                #[Start] // @phpstan-ignore method.unused (the private handler is the invalid definition under test)
                private function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'must be a protected or public, non-static method',
        ];

        yield 'private handler in a parent class' => [
            (new class () extends PayingPrivately {
                #[Start]
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'Handler ' . PayingPrivately::class . '::onBankTransferReceived() must be a protected or public, non-static method',
        ];

        yield 'static handler' => [
            (new class () extends ProcessManager {
                #[Start]
                protected static function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'must be a protected or public, non-static method',
        ];

        yield 'no parameter' => [
            (new class () extends ProcessManager {
                #[Start]
                protected function onOrderPlaced(): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'two parameters' => [
            (new class () extends ProcessManager {
                #[Start]
                protected function onOrderPlaced(OrderPlaced $event, StockReserved $other): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'scalar parameter' => [
            (new class () extends ProcessManager {
                #[Start]
                protected function onOrderPlaced(string $event): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'parameter that is not an event' => [
            (new class () extends ProcessManager {
                #[Start]
                protected function onOrderPlaced(stdClass $event): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'parameter typed with the event interface' => [
            (new class () extends ProcessManager {
                #[Start]
                protected function onAnyEvent(DomainEvent $event): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'parameter typed with an abstract event' => [
            (new class () extends ProcessManager {
                #[Start]
                protected function onAnyOrderEvent(OrderEvent $event): void
                {
                }
            })::class,
            'must take exactly one parameter typed with a concrete event class',
        ];

        yield 'union-typed parameter' => [
            (new class () extends ProcessManager {
                #[Start]
                protected function onAnyEvent(OrderPlaced|StockReserved $event): void
                {
                }
            })::class,
            'must take exactly one parameter',
        ];

        yield 'one event started on twice' => [
            (new class () extends ProcessManager {
                #[Start]
                protected function confirmOrder(OrderPlaced $event): void
                {
                }

                #[Start]
                protected function notifyWarehouse(OrderPlaced $event): void
                {
                }
            })::class,
            'handles ' . OrderPlaced::class . ' in both confirmOrder() and notifyWarehouse()',
        ];

        yield 'one event continued on twice' => [
            (new class () extends ProcessManager {
                #[Start]
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                }

                #[Step]
                protected function chargePayment(StockReserved $event): void
                {
                }

                #[Step]
                protected function shipOrder(StockReserved $event): void
                {
                }
            })::class,
            'handles ' . StockReserved::class . ' in both chargePayment() and shipOrder()',
        ];

        yield 'one event both starting and continuing' => [
            (new class () extends ProcessManager {
                #[Start]
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                }

                #[Step]
                protected function onAnotherOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'handles ' . OrderPlaced::class . ' in both onOrderPlaced() and onAnotherOrderPlaced()',
        ];

        yield 'start correlated by a missing property' => [
            (new class () extends ProcessManager {
                #[Start(correlate: 'customerId')]
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'correlates by "customerId", but ' . OrderPlaced::class . ' has no public property of that name',
        ];

        yield 'persistent process without correlated step' => [
            (new #[Persistent] class () extends ProcessManager {
                #[Start(correlate: 'orderId')]
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                }

                #[Step]
                protected function onStockReserved(StockReserved $event): void
                {
                }
            })::class,
            'has no #[Step(correlate: ...)], so no event could find a stored instance again',
        ];

        yield 'persistent state without default value' => [
            (new #[Persistent] class () extends ProcessManager {
                private string $orderId;

                #[Start(correlate: 'orderId')]
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                    $this->orderId = $event->orderId;
                }

                #[Step(correlate: 'orderId')]
                protected function onBankTransferReceived(BankTransferReceived $event): void
                {
                    $this->send(new ShipOrder($this->orderId));
                }
            })::class,
            'State property $orderId of persistent process',
        ];

        yield 'persistent dependency assigned in the constructor body' => [
            (new #[Persistent] class (new ShippingRules()) extends ProcessManager {
                private ShippingRules $shippingRules;

                public function __construct(ShippingRules $shippingRules)
                {
                    $this->shippingRules = $shippingRules;
                }

                #[Start(correlate: 'orderId')]
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                    if (!$this->shippingRules->canShip($event->orderId)) {
                        $this->end();
                    }
                }

                #[Step(correlate: 'orderId')]
                protected function onBankTransferReceived(BankTransferReceived $event): void
                {
                }
            })::class,
            'If it is a dependency, promote it in the constructor or make it readonly',
        ];

        yield 'persistent state declared twice in the hierarchy' => [
            (new #[Persistent] class () extends Reminding {
                private int $reminders = 0; // @phpstan-ignore property.onlyWritten (the duplicate name is the invalid definition under test)

                #[Start(correlate: 'orderId')]
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                    $this->reminders = 1;
                }

                #[Step(correlate: 'orderId')]
                protected function onBankTransferReceived(BankTransferReceived $event): void
                {
                }
            })::class,
            'declares state property $reminders in two classes of its hierarchy',
        ];

        yield 'step correlated by a missing property' => [
            (new class () extends ProcessManager {
                #[Start]
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                }

                #[Step(correlate: 'quantity')]
                protected function onStockReserved(StockReserved $event): void
                {
                }
            })::class,
            'correlates by "quantity", but ' . StockReserved::class . ' has no public property of that name',
        ];

        yield 'handler overridden without its attribute' => [
            (new class () extends ConfirmingOrders {
                protected function onOrderPlaced(OrderPlaced $event): void
                {
                }
            })::class,
            'Handler ' . ConfirmingOrders::class . '::onOrderPlaced() is overridden by',
        ];
    }

    #[Test]
    public function anOverriddenHandlerKeepsHandlingItsEventWhenTheOverrideRepeatsTheAttribute(): void
    {
        $overriding = new class () extends ConfirmingOrders {
            #[Start]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
            }
        };

        $handler = ProcessDefinition::of($overriding::class)->handlerFor(new OrderPlaced('order-1', 1));

        self::assertNotNull($handler);
        self::assertTrue($handler->starts);
    }

    #[Test]
    public function aSubclassMayRedeclareInheritedStateToChangeItsDefault(): void
    {
        $process = new #[Persistent] class () extends RemindingByDefault {
            protected int $maxReminders = 5;

            #[Start(correlate: 'orderId')]
            protected function onOrderPlaced(OrderPlaced $event): void
            {
            }

            #[Step(correlate: 'orderId')]
            protected function onBankTransferReceived(BankTransferReceived $event): void
            {
            }
        };

        self::assertSame(['maxReminders' => 5], ProcessDefinition::of($process::class)->stateOf($process));
    }

    #[Test]
    public function aHandlerFindsItsEventWhateverTheCaseOfItsParameterType(): void
    {
        $event = new OrderPlaced('order-1', 1); // loaded first: the autoloader cannot find a class by its miscased name
        $process = new class () extends ProcessManager {
            #[Start]
            protected function onOrderPlaced(\DomainEngine\Library\Tests\Workflow\Process\Fixture\orderplaced $event): void // @phpstan-ignore class.nameCase (the case mismatch is under test)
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
