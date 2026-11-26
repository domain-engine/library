<?php
declare(strict_types=1);

/**
 * The application every runtime's worker boots once and then serves request after request with, driving the library's
 * process managers through the reference adapter (tests/Workflow/Process/Synchronous) and the reference PDO store on a
 * SQLite file. Routes return the messages the request dispatched, as JSON; check.py asserts on them.
 *
 * Adapters are shared by the requests a worker serves, and reset after each request as a Symfony resetter would; with
 * ?adapter=request, /slow builds an adapter of its own, as concurrent coroutines need.
 */

use DomainEngine\Library\Application\Command;
use DomainEngine\Library\Application\IntegrationEvent;
use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ChargePayment;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderPlaced;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PaymentCharged;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\PrepaidOrderFulfilling;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\ReserveStock;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\StockReserved;
use DomainEngine\Library\Tests\Workflow\Process\Store\PdoProcessStore;
use DomainEngine\Library\Tests\Workflow\Process\Synchronous\InMemoryApplication;
use DomainEngine\Library\Workflow\Process\Exception\CorrelationConflict;
use DomainEngine\Library\Workflow\Process\ProcessDefinition;

require '/app/vendor/autoload.php';

final class SmokeApp
{
    private const DATABASE = '/tmp/process-store.sqlite';

    private int $served = 0;

    private bool $failCharging = false;

    private PDO $pdo;

    private InMemoryApplication $prepaid;

    private InMemoryApplication $fulfilment;

    private ?InMemoryApplication $slow = null;

    public function __construct(private readonly string $runtime)
    {
        // Warm the worker: every definition is read once, at boot.
        ProcessDefinition::of(PrepaidOrderFulfilling::class);
        ProcessDefinition::of(OrderFulfilling::class);

        $this->pdo = self::connect();
        $this->prepaid = new InMemoryApplication(
            [PrepaidOrderFulfilling::class => static fn (): PrepaidOrderFulfilling => new PrepaidOrderFulfilling()],
            new PdoProcessStore($this->pdo),
        );
        $this->fulfilment = $this->newFulfilment();
    }

    /**
     * @return array{int, string} status and JSON body
     */
    public function handle(string $uri): array
    {
        ++$this->served;
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $order = is_string($query['order'] ?? null) ? $query['order'] : 'order-1';

        try {
            $dispatched = match (parse_url($uri, PHP_URL_PATH)) {
                '/info' => [],
                '/place' => $this->inTransaction(new OrderPlaced($order, (int) ($query['quantity'] ?? 1))),
                '/receive' => $this->inTransaction(new BankTransferReceived($order)),
                '/fail' => $this->failing(new OrderPlaced($order, 1)),
                '/stray' => self::during($this->fulfilment, new StockReserved($order)),
                '/slow' => self::during(
                    'request' === ($query['adapter'] ?? 'shared') ? $this->newFulfilment(slow: true) : $this->slowFulfilment(),
                    new OrderPlaced($order, 1),
                ),
                default => throw new DomainException('Unknown route.'),
            };

            return [200, $this->json(['dispatched' => $dispatched])];
        } catch (CorrelationConflict $conflict) {
            return [409, $this->json(['error' => $conflict->getMessage()])];
        } catch (Throwable $failure) {
            return [500, $this->json(['error' => $failure::class . ': ' . $failure->getMessage()])];
        }
    }

    /**
     * What the runtime's resetter does between two requests.
     */
    public function afterRequest(): void
    {
        $this->prepaid->reset();
        $this->fulfilment->reset();
        $this->slow?->reset();
        $this->failCharging = false;
    }

    /**
     * @return list<string>
     */
    private function inTransaction(DomainEvent $event): array
    {
        $this->pdo->exec('BEGIN IMMEDIATE');

        try {
            $dispatched = self::during($this->prepaid, $event);
            $this->pdo->exec('COMMIT');

            return $dispatched;
        } catch (Throwable $failure) {
            $this->pdo->exec('ROLLBACK');

            throw $failure;
        }
    }

    /**
     * @return list<string>
     */
    private function failing(DomainEvent $event): array
    {
        $this->failCharging = true;

        return self::during($this->fulfilment, $event);
    }

    private function slowFulfilment(): InMemoryApplication
    {
        return $this->slow ??= $this->newFulfilment(slow: true);
    }

    private function newFulfilment(bool $slow = false): InMemoryApplication
    {
        return (new InMemoryApplication([OrderFulfilling::class => static fn (): OrderFulfilling => new OrderFulfilling()], new PdoProcessStore(self::connect())))
            ->handles(ReserveStock::class, static function (ReserveStock $command) use ($slow): array {
                if ($slow) {
                    usleep(300_000); // waits for I/O; under Swoole with hooks, another coroutine runs meanwhile
                }

                return [new StockReserved($command->orderId)];
            })
            ->handles(ChargePayment::class, function (ChargePayment $command): array {
                if ($this->failCharging) {
                    throw new RuntimeException('Payment provider unavailable.');
                }

                return [new PaymentCharged($command->orderId)];
            });
    }

    /**
     * The messages the application dispatched while $event was processed.
     *
     * @return list<string>
     */
    private static function during(InMemoryApplication $application, DomainEvent $event): array
    {
        $before = count($application->dispatched());

        try {
            $application->happened($event);
        } finally {
            $dispatched = array_slice($application->dispatched(), $before);
        }

        return array_map(self::describe(...), $dispatched);
    }

    private static function describe(Command|IntegrationEvent $message): string
    {
        $class = substr(strrchr($message::class, '\\') ?: $message::class, 1);
        $fields = get_object_vars($message);

        return $class . '(' . implode(', ', array_map(strval(...), $fields)) . ')';
    }

    private static function connect(): PDO
    {
        $pdo = new PDO('sqlite:' . self::DATABASE);
        $pdo->setAttribute(PDO::ATTR_TIMEOUT, 5);

        foreach (PdoProcessStore::SCHEMA as $table) {
            $pdo->exec(str_replace('CREATE TABLE', 'CREATE TABLE IF NOT EXISTS', $table));
        }

        return $pdo;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function json(array $body): string
    {
        return json_encode(['runtime' => $this->runtime, 'pid' => getmypid(), 'served' => $this->served] + $body, JSON_THROW_ON_ERROR);
    }
}
