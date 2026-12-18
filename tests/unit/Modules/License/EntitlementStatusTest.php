<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\License;

use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Modules\License\Application\Commands\ChangeEntitlementStatus;
use Modules\License\Domain\Entities\Entitlement;
use Modules\License\Domain\Enums\EntitlementStatus;
use Modules\License\Domain\Exceptions\EntitlementNotFound;
use Modules\License\Domain\Exceptions\InvalidEntitlementStatus;
use Tests\Support\License\FixedClock;
use Tests\Support\License\InMemoryEntitlementRepository;
use Tests\Support\License\SpyAuditWriter;
use Tests\Support\License\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Entitlement status machine coverage (LIC-005; unit lane per
 * CONVENTIONS.md). The MAP is enforced through Common\State\TransitionGuard
 * exactly like the sibling status machines (ProductStatus,
 * ApplicationStatus). The command-level cases below stop BEFORE the
 * transaction wrapper (typed rejection inputs + missing target), keeping
 * this lane free of database access.
 *
 * @covers LIC-005
 */
final class EntitlementStatusTest extends TestCase
{
    public function testMapCoversEveryEnumCaseAsSource(): void
    {
        foreach (EntitlementStatus::caseValues() as $status) {
            $this->assertArrayHasKey(
                $status,
                EntitlementStatus::MAP,
                sprintf('Every EntitlementStatus case ("%s") must be a MAP source.', $status),
            );
        }
    }

    public function testMapTargetsAreKnownCases(): void
    {
        foreach (EntitlementStatus::MAP as $targets) {
            foreach ($targets as $target) {
                $this->assertContains($target, EntitlementStatus::caseValues());
            }
        }
    }

    public function testActiveToRevokedIsAllowed(): void
    {
        TransitionGuard::assert('active', 'revoked', EntitlementStatus::MAP, 'entitlement');

        $this->expectNotToPerformAssertions();
    }

    public function testRevokedToActiveIsAllowed(): void
    {
        TransitionGuard::assert('revoked', 'active', EntitlementStatus::MAP, 'entitlement');

        $this->expectNotToPerformAssertions();
    }

    public function testSelfTransitionsAreRejected(): void
    {
        $this->expectException(InvalidTransitionException::class);

        TransitionGuard::assert('active', 'active', EntitlementStatus::MAP, 'entitlement');
    }

    public function testRevokedToRevokedIsRejected(): void
    {
        $this->expectException(InvalidTransitionException::class);

        TransitionGuard::assert('revoked', 'revoked', EntitlementStatus::MAP, 'entitlement');
    }

    public function testActiveAuthorizesDownloadsAndRevokedDoesNot(): void
    {
        $this->assertTrue(EntitlementStatus::ACTIVE->authorizesDownloads());
        $this->assertFalse(EntitlementStatus::REVOKED->authorizesDownloads());
    }

    public function testEntityWithStatusCarriesReasonAndChangedAt(): void
    {
        $entitlement = Entitlement::issue(buyerId: 7, orderId: 5, orderItemId: 101, productId: 201, assetVersionId: 41);

        $revoked = $entitlement->withStatus(
            EntitlementStatus::REVOKED,
            'support revocation — case #77',
            new \DateTimeImmutable('2026-12-18 13:00:00'),
        );

        $this->assertSame(EntitlementStatus::REVOKED, $revoked->status);
        $this->assertSame('support revocation — case #77', $revoked->statusReason);
        $this->assertSame('2026-12-18 13:00:00', $revoked->statusChangedAt?->format('Y-m-d H:i:s'));
        // Identity is untouched by the copy.
        $this->assertSame($entitlement->buyerId, $revoked->buyerId);
        $this->assertSame($entitlement->orderItemId, $revoked->orderItemId);
    }

    // ----------------------------------------------------------------
    // Command-level rejection paths (pre-transaction: no DB touched)
    // ----------------------------------------------------------------

    private function command(): ChangeEntitlementStatus
    {
        return new ChangeEntitlementStatus(
            new InMemoryEntitlementRepository(),
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        );
    }

    public function testUnknownTargetStatusIsRejectedWithTypedException(): void
    {
        $this->expectException(InvalidEntitlementStatus::class);

        $this->command()->handle(1, 1, 'expired', 'policy');
    }

    public function testMissingEntitlementThrowsEntitlementNotFound(): void
    {
        $this->expectException(EntitlementNotFound::class);

        $this->command()->handle(1, 404, 'revoked', 'missing target');
    }

    public function testSelfTransitionThroughCommandThrowsInvalidTransition(): void
    {
        $repository = new InMemoryEntitlementRepository();
        $repository->insertWithSnapshot(
            \Modules\License\Domain\Entities\LicenseSnapshot::fromOrderItem(
                ['id' => 101, 'product_id' => 201, 'unit_price_minor' => 100, 'license_snapshot' => ['name' => 'Desktop']],
                'USD',
            ),
            Entitlement::issue(7, 5, 101, 201, 41),
        );

        $command = new ChangeEntitlementStatus($repository, new SpyOutbox(), new SpyAuditWriter(), new FixedClock());

        $this->expectException(InvalidTransitionException::class);

        $command->handle(1, 1, 'active', 'self-transition rejected');
    }
}
