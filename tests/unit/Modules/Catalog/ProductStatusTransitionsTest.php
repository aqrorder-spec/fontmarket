<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Catalog;

use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Tests\Support\TestCase;

/**
 * Product status machine (CAT-007; PRD §6.3 "Status produk" + alternatives).
 *
 * Legal/illegal edges, role-relevant target lists, public visibility gate
 * (REA-MAP invariant 1), terminal states, self-transitions — all against
 * the TRANSITIONS allowed-map consumed by TransitionGuard.
 *
 * @covers CAT-007
 */
final class ProductStatusTransitionsTest extends TestCase
{
    public function testAllowedMapCoversEveryEnumCaseExactly(): void
    {
        $map = ProductStatus::TRANSITIONS;

        self::assertSame(
            array_values(array_map(static fn (ProductStatus $case): string => $case->value, ProductStatus::cases())),
            array_keys($map),
            'Every ProductStatus case must have exactly one allowed-map entry (drift guard).',
        );

        foreach ($map as $targets) {
            foreach ($targets as $target) {
                self::assertContains($target, ProductStatus::caseValues());
            }
        }
    }

    public function testMainlineLifecycleIsLegal(): void
    {
        // draft → submitted → under_review → approved → published → archived
        TransitionGuard::assert('draft', 'submitted', ProductStatus::TRANSITIONS, 'test');
        TransitionGuard::assert('submitted', 'under_review', ProductStatus::TRANSITIONS, 'test');
        TransitionGuard::assert('under_review', 'approved', ProductStatus::TRANSITIONS, 'test');
        TransitionGuard::assert('approved', 'published', ProductStatus::TRANSITIONS, 'test');
        TransitionGuard::assert('published', 'archived', ProductStatus::TRANSITIONS, 'test');

        $published = ProductStatus::PUBLISHED;
        self::assertTrue($published->isPubliclyVisible());
        self::assertFalse($published->isTerminal());
    }

    public function testUnderReviewDecidesToRejectedAndChangesRequested(): void
    {
        $this->expectNotToPerformAssertions();

        TransitionGuard::assert('under_review', 'rejected', ProductStatus::TRANSITIONS, 'test');
        TransitionGuard::assert('under_review', 'changes_requested', ProductStatus::TRANSITIONS, 'test');
    }

    public function testChangesRequestedReturnsToDraftOrResubmits(): void
    {
        $this->expectNotToPerformAssertions();

        TransitionGuard::assert('changes_requested', 'draft', ProductStatus::TRANSITIONS, 'test');
        TransitionGuard::assert('changes_requested', 'submitted', ProductStatus::TRANSITIONS, 'test');
    }

    public function testPublishedSuspendsAndSuspensionResolves(): void
    {
        $this->expectNotToPerformAssertions();

        // published → suspended oleh moderator/admin.
        TransitionGuard::assert('published', 'suspended', ProductStatus::TRANSITIONS, 'test');

        // suspended → under_review | published (authorized roles only).
        TransitionGuard::assert('suspended', 'under_review', ProductStatus::TRANSITIONS, 'test');
        TransitionGuard::assert('suspended', 'published', ProductStatus::TRANSITIONS, 'test');
    }

    public function testShortcutsAreIllegal(): void
    {
        // No skipping the machine: draft cannot be approved/published directly.
        foreach (['approved', 'published', 'under_review', 'rejected', 'archived', 'suspended', 'changes_requested'] as $target) {
            self::assertFalse(
                TransitionGuard::canTransition('draft', $target, ProductStatus::TRANSITIONS),
                sprintf('draft -> %s must be blocked.', $target),
            );
        }

        self::assertFalse(TransitionGuard::canTransition('submitted', 'approved', ProductStatus::TRANSITIONS));
        self::assertFalse(TransitionGuard::canTransition('submitted', 'published', ProductStatus::TRANSITIONS));

        // under_review cannot publish directly.
        self::assertFalse(TransitionGuard::canTransition('under_review', 'published', ProductStatus::TRANSITIONS));
        // approved cannot revert to draft.
        self::assertFalse(TransitionGuard::canTransition('approved', 'draft', ProductStatus::TRANSITIONS));
        // published cannot go back to draft.
        self::assertFalse(TransitionGuard::canTransition('published', 'draft', ProductStatus::TRANSITIONS));
        // suspended cannot be archived.
        self::assertFalse(TransitionGuard::canTransition('suspended', 'archived', ProductStatus::TRANSITIONS));
    }

    public function testRejectedAndArchivedAreTerminal(): void
    {
        foreach (['rejected', 'archived'] as $terminal) {
            foreach (ProductStatus::caseValues() as $target) {
                if ($target === $terminal) {
                    continue;
                }

                self::assertFalse(
                    TransitionGuard::canTransition($terminal, $target, ProductStatus::TRANSITIONS),
                    sprintf('%s -> %s must be blocked (terminal state).', $terminal, $target),
                );
            }

            self::assertTrue(ProductStatus::from($terminal)->isTerminal());
        }
    }

    public function testSelfTransitionIsAlwaysRejected(): void
    {
        foreach (ProductStatus::caseValues() as $status) {
            self::assertFalse(
                TransitionGuard::canTransition($status, $status, ProductStatus::TRANSITIONS),
                sprintf('%s -> %s self-transition must be blocked.', $status, $status),
            );
        }
    }

    public function testOnlyPublishedIsPubliclyVisible(): void
    {
        // REA-MAP invariant 1: public catalog = published (+not suspended,
        // +eligible creator, +asset/metadata conditions). Every other
        // status — including approved-but-unpublished — stays hidden.
        foreach (ProductStatus::cases() as $status) {
            self::assertSame(
                $status === ProductStatus::PUBLISHED,
                $status->isPubliclyVisible(),
                sprintf('%s public visibility is wrong.', $status->value),
            );
        }
    }

    public function testEditableStatesAreDraftAndChangesRequested(): void
    {
        foreach (ProductStatus::cases() as $status) {
            self::assertSame(
                in_array($status, [ProductStatus::DRAFT, ProductStatus::CHANGES_REQUESTED], true),
                $status->isEditable(),
                sprintf('%s editability is wrong.', $status->value),
            );
        }
    }

    public function testModerationAndSuspensionTargetSurfaces(): void
    {
        self::assertSame(
            ['approved', 'rejected', 'changes_requested'],
            ProductStatus::moderationTargets(),
        );

        self::assertSame(
            ['under_review', 'published'],
            ProductStatus::suspensionTargets(),
        );

        self::assertTrue(ProductStatus::SUBMITTED->awaitsModeration());
        self::assertTrue(ProductStatus::UNDER_REVIEW->awaitsModeration());
        self::assertFalse(ProductStatus::PUBLISHED->awaitsModeration());
    }

    public function testInvalidTransitionExceptionCarriesContext(): void
    {
        try {
            TransitionGuard::assert('draft', 'published', ProductStatus::TRANSITIONS, 'products#1');
            $this->fail('InvalidTransitionException was expected.');
        } catch (InvalidTransitionException $exception) {
            self::assertSame('draft', $exception->from);
            self::assertSame('published', $exception->to);
            self::assertSame('products#1', $exception->context);
        }
    }

    public function testAssertValidCaseAcceptsMachineStatesAndRejectsUnknown(): void
    {
        foreach (ProductStatus::caseValues() as $value) {
            TransitionGuard::assertValidCase($value, ProductStatus::caseValues());
        }

        $this->expectException(\InvalidArgumentException::class);
        TransitionGuard::assertValidCase('in_review', ProductStatus::caseValues());
    }
}
