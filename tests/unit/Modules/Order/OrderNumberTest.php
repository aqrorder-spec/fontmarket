<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Order;

use Modules\Order\Config\OrderRules;
use Modules\Order\Domain\ValueObjects\OrderNumber;
use Tests\Support\TestCase;

/**
 * Public order reference format (PAY-001): FM- + 22 base62 chars,
 * server-generated, validated on every inbound use; the config-layer
 * re-export never drifts from the value object pattern.
 *
 * @covers PAY-001
 */
final class OrderNumberTest extends TestCase
{
    public function testGenerateMatchesTheCanonicalPattern(): void
    {
        for ($draw = 0; $draw < 50; $draw++) {
            $number = OrderNumber::generate();

            self::assertSame(1, preg_match(OrderNumber::PATTERN, $number->value));
            self::assertSame('FM-', substr($number->value, 0, 3));
            self::assertSame(25, strlen($number->value));
        }
    }

    public function testGeneratedNumbersAreUniqueAcrossDraws(): void
    {
        $draws = [];

        for ($draw = 0; $draw < 200; $draw++) {
            $draws[] = OrderNumber::generate()->value;
        }

        self::assertCount(200, array_unique($draws), 'Order numbers are probabilistically unique (62^22 space).');
    }

    public function testFromStringAcceptsAValidReference(): void
    {
        $minted  = OrderNumber::generate();
        $parsed = OrderNumber::fromString($minted->value);

        self::assertSame($minted->value, $parsed->value);
        self::assertSame($minted->value, (string) $parsed);
    }

    public function testFromStringRejectsMalformedReferences(): void
    {
        $this->expectNotToPerformAssertions();

        $malformed = [
            '',
            'FM-',
            'FM-short',
            'FM-' . str_repeat('A', 23),
            'FM-' . str_repeat('a', 21),
            'XX-4fX9cZKa7vBq2T3wR1mN5a',
            'fm-4fX9cZKa7vBq2T3wR1mN5a',
            'FM-4fX9cZKa7vBq2T3wR1mN5!',
        ];

        foreach ($malformed as $candidate) {
            try {
                OrderNumber::fromString($candidate);
                $this->fail(sprintf('Order number "%s" must be rejected.', $candidate));
            } catch (\InvalidArgumentException) {
                // expected rejection
            }
        }
    }

    public function testIsValidGatesWithoutExceptionControlFlow(): void
    {
        self::assertTrue(OrderNumber::isValid('FM-4fX9cZKa7vBq2T3wR1mN5a'));
        self::assertFalse(OrderNumber::isValid('FM-short'));
        self::assertFalse(OrderNumber::isValid(''));
    }

    public function testConfigPatternNeverDriftsFromTheValueObject(): void
    {
        self::assertSame(
            OrderNumber::PATTERN,
            OrderRules::ORDER_NUMBER_PATTERN,
            'OrderRules must re-export the canonical OrderNumber pattern unchanged.',
        );
        self::assertSame(25, OrderRules::ORDER_NUMBER_MAX_LENGTH - 5, 'FM- prefix + 22 base62 chars.');
    }
}
