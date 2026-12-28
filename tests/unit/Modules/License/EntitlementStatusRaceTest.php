<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\License;

use Common\State\InvalidTransitionException;
use Common\Time\Clock;
use Modules\License\Application\Commands\ChangeEntitlementStatus;
use Modules\License\Domain\Entities\Entitlement;
use Modules\License\Domain\Entities\LicenseSnapshot;
use Modules\License\Domain\Enums\EntitlementStatus;
use Tests\Support\License\FakeOrderSnapshotQuery;
use Tests\Support\License\InMemoryEntitlementRepository;
use Tests\Support\License\SpyAuditWriter;
use Tests\Support\License\SpyOutbox;
use Tests\Support\TestCase;

/**
 * PM2-LIC-02 remediation lane (PM-AUD-02 finding, 2026-12-28): the
 * entitlement status change is guard-then-UNCONDITIONAL-write — two
 * parallel active→revoked transitions both record their event/audit while
 * the row reflects the last writer (the PM1-CHK-01 class on the License
 * lane; no money on the row — the status gates downloads only).
 *
 * This lane stages the exact interleaving through the UNCHANGED Clock
 * seam (the ConfirmingMidEvaluation precedent): the command's status
 * pre-read loads the row active, then the racing writer's
 * active→revoked transition lands mid-flight (the Clock double fires it
 * inside withStatus, between the read and the repository write). The
 * remediated command must surface the typed transition failure
 * re-derived from the row's CURRENT committed state, the racing
 * writer's row must stand, and NO event/audit may be recorded for the
 * loser.
 *
 * RED against the 2026-12-28 baseline: the unconditional write lands
 * silently — no typed failure, the racing writer's write stomped — that
 * failure IS the finding.
 *
 * @covers PM2-LIC-02
 */
final class EntitlementStatusRaceTest extends TestCase
{
    public function testAStatusChangeRacingARevocationSurfacesTheTypedFailureAndMovesNothing(): void
    {
        $repository = new InMemoryEntitlementRepository();

        $entitlementId = $repository->insertWithSnapshot(
            LicenseSnapshot::fromOrderItem(
                ['id' => 101, 'product_id' => 201, 'unit_price_minor' => 100, 'license_snapshot' => ['name' => 'Desktop']],
                'USD',
            ),
            Entitlement::issue(7, 5, 101, 201, 41),
        );

        $outbox = new SpyOutbox();
        $audit  = new SpyAuditWriter();

        // The mid-flight racing writer: lands its committed active→revoked
        // transition BETWEEN the command's status read and its write.
        $command = new ChangeEntitlementStatus(
            $repository,
            $outbox,
            $audit,
            new RacingRevocationClock($repository, $entitlementId),
        );

        try {
            $command->handle(99, $entitlementId, 'revoked', 'support revocation — case #77');
            self::fail('Expected the typed transition failure for the raced entitlement.');
        } catch (InvalidTransitionException $raced) {
            self::assertSame('revoked', $raced->from, 'The failure re-derives from the row\'s CURRENT committed state.');
        }

        $stored = $repository->findById($entitlementId);

        self::assertNotNull($stored);
        self::assertSame(EntitlementStatus::REVOKED, $stored->status, 'The racing writer\'s transition stands.');
        self::assertSame('racing-writer', $stored->statusReason, 'The loser\'s write never stomps the racing writer\'s reason.');

        self::assertSame([], $outbox->events, 'The loser records NO status-changed event.');
        self::assertSame([], $audit->targetIdsFor('license.entitlement_status_changed'), 'The loser records NO audit row.');
    }
}

/**
 * Clock seam double (test infrastructure only): answers the fixed time
 * AND lands the concurrent active→revoked transition mid-flight (inside
 * withStatus — between the command's status read and its repository
 * write). The Clock contract is stable across the batch's GREEN half.
 */
final class RacingRevocationClock implements Clock
{
    public function __construct(
        private readonly InMemoryEntitlementRepository $repository,
        private readonly int $entitlementId,
    ) {
    }

    public function now(): \DateTimeImmutable
    {
        $stored = $this->repository->findById($this->entitlementId);

        if ($stored !== null && $stored->status === EntitlementStatus::ACTIVE) {
            // The concurrent writer's committed transition lands RIGHT NOW.
            $this->repository->rows[$this->entitlementId] = $stored->withStatus(
                EntitlementStatus::REVOKED,
                'racing-writer',
                new \DateTimeImmutable('2026-12-18 11:00:00'),
            );
        }

        return new \DateTimeImmutable('2026-12-18 12:00:00');
    }

    public function nowString(): string
    {
        return '2026-12-18 12:00:00';
    }
}
