<?php
declare(strict_types=1);

namespace DomainEngine\Library\Tests\Workflow\Process;

use DomainEngine\Library\Domain\DomainEvent;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\BankTransferReceived;
use DomainEngine\Library\Tests\Workflow\Process\Fixture\OrderNumber;
use DomainEngine\Library\Workflow\Process\Correlation;
use DomainEngine\Library\Workflow\Process\Exception\ProcessContractViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Stringable;

final class CorrelationTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function identifiers(): iterable
    {
        yield 'int' => [42, '42'];
        yield 'string' => ['order-1', 'order-1'];
        yield 'int value object' => [OrderNumber::of(42), '42'];
        yield 'stringable value object' => [
            new class () implements Stringable {
                public function __toString(): string
                {
                    return 'order-1';
                }
            },
            'order-1',
        ];
    }

    #[Test]
    #[DataProvider('identifiers')]
    public function anIdentifierIsComparedAsAString(mixed $identifier, string $value): void
    {
        self::assertSame($value, Correlation::of('orderId', $identifier)->value);
    }

    #[Test]
    public function aCorrelationIsAmongTheCorrelationsEqualToIt(): void
    {
        $correlations = [Correlation::of('orderId', 'order-1'), Correlation::of('transferId', 'transfer-1')];

        self::assertTrue(Correlation::of('transferId', 'transfer-1')->isAmong($correlations));
        self::assertFalse(Correlation::of('transferId', 'order-1')->isAmong($correlations));
        self::assertFalse(Correlation::of('orderId', 'order-1')->isAmong([]));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nonIdentifiers(): iterable
    {
        yield 'float' => [4.2];
        yield 'bool' => [true];
        yield 'array' => [['order-1']];
        yield 'object' => [new stdClass()];
    }

    #[Test]
    #[DataProvider('nonIdentifiers')]
    public function aValueThatIsNotAnIdentifierIsRefused(mixed $value): void
    {
        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('Cannot correlate by "orderId"');

        Correlation::of('orderId', $value);
    }

    #[Test]
    public function anEventCarriesTheCorrelationOfItsProperty(): void
    {
        self::assertEquals(
            Correlation::of('orderId', 'order-1'),
            Correlation::carriedBy(new BankTransferReceived('order-1'), 'orderId'),
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function absentIdentifiers(): iterable
    {
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'id object of an entity not stored yet' => [
            new class () implements Stringable {
                public function __toString(): string
                {
                    return '';
                }
            },
        ];
    }

    #[Test]
    #[DataProvider('absentIdentifiers')]
    public function anEventWithoutIdentifierCarriesNoCorrelation(mixed $absent): void
    {
        $event = new class ($absent) implements DomainEvent {
            public function __construct(public mixed $orderId)
            {
            }
        };

        self::assertNull(Correlation::carriedBy($event, 'orderId'));
    }

    #[Test]
    public function aCorrelationNeedsAValue(): void
    {
        $this->expectException(ProcessContractViolation::class);
        $this->expectExceptionMessage('Cannot correlate by "orderId" without a value');

        Correlation::of('orderId', '');
    }

    #[Test]
    public function equalityComparesThePropertyAsWellAsTheValue(): void
    {
        $correlation = Correlation::of('orderId', 42);

        self::assertTrue($correlation->equals(Correlation::of('orderId', OrderNumber::of(42))));
        self::assertFalse($correlation->equals(Correlation::of('orderId', 43)));
        self::assertFalse($correlation->equals(Correlation::of('customerId', 42)));
    }
}
