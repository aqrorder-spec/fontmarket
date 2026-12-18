<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Checkout;

use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;
use Tests\Support\TestCase;

/**
 * Checkout session state machine (CHK-001..004; PRD §6.5): the MAP is the
 * single source of truth — every allowed edge passes TransitionGuard,
 * every forbidden edge (including self-transitions and any outgoing edge
 * from a terminal state) throws; the map keys/values never drift from
 * the enum cases (drift lock, OrderStatusTest pattern).
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
final class CheckoutSessionStatusTest extends TestCase
{
    // ----------------------------------------------------------------
    // Allowed edges (from -> to matrix)
    // ----------------------------------------------------------------

    /**
     * @return list<array{CheckoutSessionStatus, CheckoutSessionStatus}>
     */
    public static function allowedEdges(): array
    {
        return [
            [CheckoutSessionStatus::INITIATED, CheckoutSessionStatus::CONFIRMED],
            [CheckoutSessionStatus::INITIATED, CheckoutSessionStatus::ABANDONED],
            [CheckoutSessionStatus::INITIATED, CheckoutSessionStatus::FAILED],
            [CheckoutSessionStatus::CONFIRMED, CheckoutSessionStatus::COMPLETED],
            [CheckoutSessionStatus::CONFIRMED, CheckoutSessionStatus::ABANDONED],
        ];
    }

    /**
     * @dataProvider allowedEdges
     */
    public function testAllowsEveryMappedEdge(CheckoutSessionStatus $from, CheckoutSessionStatus $to): void
    {
        TransitionGuard::assert($from, $to, CheckoutSessionStatus::MAP, 'checkout.status-test');

        $this->expectNotToPerformAssertions();
    }

    // ----------------------------------------------------------------
    // Forbidden edges (every from -> every non-neighbor)
    // ----------------------------------------------------------------

    /**
     * @return list<array{CheckoutSessionStatus, CheckoutSessionStatus}>
     */
    public static function forbiddenEdges(): array
    {
        $cases = CheckoutSessionStatus::cases();

        $edges = [];

        foreach ($cases as $from) {
            foreach ($cases as $to) {
                $allowed = in_array($to->value, CheckoutSessionStatus::MAP[$from->value], true);

                if (! $allowed) {
                    // Includes self-transitions (guarded separately) and
                    // every outgoing edge of a terminal state.
                    $edges[] = [$from, $to];
                }
            }
        }

        return $edges;
    }

    /**
     * @dataProvider forbiddenEdges
     */
    public function testRejectsEveryUnmappedEdge(CheckoutSessionStatus $from, CheckoutSessionStatus $to): void
    {
        $this->expectException(InvalidTransitionException::class);

        TransitionGuard::assert($from, $to, CheckoutSessionStatus::MAP, 'checkout.status-test');
    }

    // ----------------------------------------------------------------
    // Terminal / actionable helpers + drift lock
    // ----------------------------------------------------------------

    public function testTerminalStatesAcceptNoOutgoingEdge(): void
    {
        foreach ([CheckoutSessionStatus::COMPLETED, CheckoutSessionStatus::ABANDONED, CheckoutSessionStatus::FAILED] as $status) {
            self::assertTrue($status->isTerminal());
            self::assertSame([], CheckoutSessionStatus::MAP[$status->value]);
        }
    }

    public function testActionableStatusesAreInitiatedAndConfirmedOnly(): void
    {
        foreach (CheckoutSessionStatus::cases() as $status) {
            self::assertSame($status->isActionable(), in_array($status, [
                CheckoutSessionStatus::INITIATED,
                CheckoutSessionStatus::CONFIRMED,
            ], true), sprintf('Actionability of %s is wrong.', $status->value));
        }
    }

    public function testMapKeysAndValuesNeverDriftFromTheEnumCases(): void
    {
        $caseValues = CheckoutSessionStatus::caseValues();

        self::assertSame($caseValues, array_keys(CheckoutSessionStatus::MAP), 'MAP keys must be exactly the enum cases.');

        foreach (CheckoutSessionStatus::MAP as $targets) {
            foreach ($targets as $target) {
                self::assertContains($target, $caseValues, 'MAP targets must be enum cases.');
            }
        }
    }
}
