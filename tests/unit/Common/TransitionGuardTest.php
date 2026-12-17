<?php

declare(strict_types=1);

namespace Tests\Unit\Common;

use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Tests\Support\TestCase;

/**
 * State machine guard behavior (PRD invariant 12: transitions validated
 * against current state; §6.3 all transitions through domain use case).
 *
 * @covers PRD CAT-007 PAY-004
 */
final class TransitionGuardTest extends TestCase
{
    private const MAP = [
        'draft'    => ['submitted', 'archived'],
        'submitted' => ['under_review', 'draft'],
    ];

    public function testAllowedTransitionPasses(): void
    {
        TransitionGuard::assert('draft', 'submitted', self::MAP, 'product.submit');

        $this->assertTrue(TransitionGuard::canTransition('draft', 'submitted', self::MAP));
        $this->assertFalse(TransitionGuard::canTransition('draft', 'published', self::MAP));
    }

    public function testInvalidTransitionThrowsWithContext(): void
    {
        try {
            TransitionGuard::assert('draft', 'published', self::MAP, 'product.publish');
            $this->fail('expected exception');
        } catch (InvalidTransitionException $e) {
            $this->assertSame('draft', $e->from);
            $this->assertSame('published', $e->to);
            $this->assertStringContainsString('product.publish', $e->getMessage());
        }
    }

    public function testSelfTransitionRejected(): void
    {
        $this->expectException(InvalidTransitionException::class);
        TransitionGuard::assert('draft', 'draft', self::MAP);
    }

    public function testUnknownSourceRejected(): void
    {
        $this->expectException(InvalidTransitionException::class);
        TransitionGuard::assert('unknown', 'draft', self::MAP);
    }
}
