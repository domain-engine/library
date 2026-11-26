# DomainEngine Library

[![License: NCOL v1.0](https://img.shields.io/badge/License-NCOL%20v1.0-blue.svg)](LICENSE)
[![PHP Version](https://img.shields.io/badge/php-%5E8.2-8892BF.svg)](https://www.php.net/)

Building blocks for business logic in PHP: value objects, events, commands and process managers — small objects with
one job each, free of any framework and easy to test.

You don't need to know Domain-Driven Design to use it. New to the terms? Start with
[Concepts](docs/concepts.md); everything else is in the [documentation](docs/README.md).

## What's inside

| Building block | Use it to… |
|---|---|
| **Value objects** — `IntValue`, `StringValue`, `BoolValue` | give a plain value its own type and rules: an e-mail address, a quantity |
| **Domain events** — `DomainEvent`, `EventBus` | record a fact that happened: `OrderPlaced` |
| **Aggregate roots** — `AggregateRoot`, `RecordsEvents` | keep the business rules of one object together and record what happened |
| **Commands** — `Command`, `CommandBus` | ask for something to be done: `ReserveStock` |
| **Integration events** — `IntegrationEvent`, `IntegrationEventBus` | tell other systems what happened |
| **Process managers** — `ProcessManager` | decide what happens next when an event occurs, across several steps and, if needed, across requests |

Queries and read models are in development.

## Requirements

- PHP 8.2 or higher
- Composer

## Installation

```bash
composer require domain-engine/library
```

## Usage

### Value objects

```php
use DomainEngine\Library\Domain\Value\StringValue;

final readonly class Email extends StringValue
{
    public static function of(string $value): self
    {
        if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid email address.');
        }

        return new self($value);
    }
}
```

### Domain events

```php
use DomainEngine\Library\Domain\DomainEvent;

final readonly class UserRegistered implements DomainEvent
{
    public function __construct(
        public string $userId,
        public string $email,
    ) {
    }
}
```

### Aggregates

```php
use DomainEngine\Library\Domain\AggregateRoot;
use DomainEngine\Library\Domain\RecordsEvents;

final class Stock implements AggregateRoot
{
    use RecordsEvents;

    public function __construct(
        private int $available,
    ) {
    }

    public function reserve(string $orderId, int $quantity): void
    {
        if ($quantity > $this->available) {
            $this->recordThat(new StockUnavailable($orderId));

            return;
        }

        $this->available -= $quantity;
        $this->recordThat(new StockReserved($orderId));
    }
}
```

The command handler saves the aggregate, then dispatches `$stock->releaseEvents()` through your `EventBus`.

### Commands

```php
use DomainEngine\Library\Application\Command;

final readonly class RegisterUser implements Command
{
    public function __construct(
        public string $email,
        public string $password,
    ) {
    }
}
```

### Process managers

The simplest process manager — *"whenever an order is placed, confirm it to the customer"* — and its test:

```php
final class OrderConfirming extends ProcessManager
{
    #[Start]
    protected function onOrderPlaced(OrderPlaced $event): void
    {
        $this->send(new SendOrderConfirmation($event->orderId));
    }
}
```

```php
$process = new OrderConfirming();
$process->handle(new OrderPlaced('order-1', 1));

self::assertEquals([new SendOrderConfirmation('order-1')], $process->releaseMessages());
```

Workflows with several steps, and ones that wait days for an answer, are written the same way:
[tutorial](docs/process-managers/tutorial.md).

## Development

The test suite and static analysis need PHP 8.2+ with the `dom`, `xml`, `xmlwriter` and `mbstring` extensions.

```bash
composer install
composer check          # phpstan (level max) + phpunit
```

Without a local PHP toolchain, use the official image:

```bash
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app php:8.2-cli vendor/bin/phpunit
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app php:8.2-cli vendor/bin/phpstan analyse --memory-limit=512M
```

## Contributing

Contributions are welcome! Please feel free to submit a Pull Request, feedback or Idea. Design decisions, the roadmap
and maintainer notes are in [spec](spec/README.md).

## License

This project is licensed under the Non-Commercial Open License (NCOL) v1.0 — see [LICENSE](LICENSE).
