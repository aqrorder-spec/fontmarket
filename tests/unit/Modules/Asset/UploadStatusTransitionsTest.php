<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\State\UploadTransitions;
use Tests\Support\TestCase;

/**
 * Upload lifecycle machine (STR-004/STR-006/STR-007; PRD §6.8 defines the
 * machine explicitly — legal and illegal edges verified against the
 * allowed-map).
 *
 * @covers STR-004 STR-006 STR-007
 */
final class UploadStatusTransitionsTest extends TestCase
{
    public function testAllowedMapCoversEveryEnumCaseExactly(): void
    {
        $map = UploadTransitions::MAP;

        self::assertSame(
            array_values(array_map(static fn (UploadStatus $case): string => $case->value, UploadStatus::cases())),
            array_keys($map),
            'Every UploadStatus case must have exactly one allowed-map entry (drift guard).',
        );

        foreach ($map as $targets) {
            foreach ($targets as $target) {
                self::assertContains($target, UploadStatus::caseValues());
            }
        }
    }

    public function testSuccessPathWalksExactlyThePrdLifecycle(): void
    {
        // TransitionGuard::assert() verifies legality by THROWING (void API);
        // the expectation below keeps phpunit's risky-test gate satisfied.
        $this->expectNotToPerformAssertions();

        $path = [
            ['initiated', 'uploading'],
            ['uploading', 'uploaded'],
            ['uploaded', 'quarantined'],
            ['quarantined', 'scanning'],
            ['scanning', 'validated'],
            ['validated', 'ready'],
        ];

        foreach ($path as [$from, $to]) {
            TransitionGuard::assert($from, $to, UploadTransitions::MAP, 'test');
        }
    }

    public function testPrdFailPathsAreLegal(): void
    {
        $this->expectNotToPerformAssertions();

        // PRD §6.8: uploading -> failed; scanning -> rejected;
        // validated -> rejected (integrity/metadata check failed).
        TransitionGuard::assert('uploading', 'failed', UploadTransitions::MAP, 'test');
        TransitionGuard::assert('scanning', 'rejected', UploadTransitions::MAP, 'test');
        TransitionGuard::assert('validated', 'rejected', UploadTransitions::MAP, 'test');
    }

    public function testReadyIsReachableOnlyThroughValidated(): void
    {
        // STR-006: an asset can NEVER be ready before the scan completed —
        // every other state lacks a ready edge.
        foreach (UploadStatus::caseValues() as $from) {
            if ($from === 'validated') {
                continue;
            }

            self::assertFalse(
                TransitionGuard::canTransition($from, 'ready', UploadTransitions::MAP),
                sprintf('%s -> ready must be blocked (STR-006).', $from),
            );
        }

        self::assertTrue(TransitionGuard::canTransition('validated', 'ready', UploadTransitions::MAP));
    }

    public function testSkippingTheInspectionStagesIsBlocked(): void
    {
        // uploaded/quarantined cannot leap to validated/ready: the scanning
        // stage is mandatory (STR-006).
        foreach (['uploaded', 'quarantined'] as $from) {
            foreach (['validated', 'ready'] as $to) {
                self::assertFalse(
                    TransitionGuard::canTransition($from, $to, UploadTransitions::MAP),
                    sprintf('%s -> %s must be blocked (inspection is mandatory).', $from, $to),
                );
            }
        }
    }

    public function testInitiatedHasOnlyTheUploadingEdge(): void
    {
        foreach (['uploaded', 'failed', 'quarantined', 'ready', 'rejected'] as $target) {
            self::assertFalse(
                TransitionGuard::canTransition('initiated', $target, UploadTransitions::MAP),
                sprintf('initiated -> %s must be blocked.', $target),
            );
        }
    }

    public function testUploadingCannotLandInTerminalContentStates(): void
    {
        // Fail edge from uploading is ONLY failed; rejections are content
        // outcomes reserved for the scanning/validated stages.
        foreach (['rejected', 'ready', 'quarantined'] as $target) {
            self::assertFalse(
                TransitionGuard::canTransition('uploading', $target, UploadTransitions::MAP),
                sprintf('uploading -> %s must be blocked.', $target),
            );
        }
    }

    public function testTerminalStatesHaveNoOutgoingEdges(): void
    {
        foreach (['ready', 'failed', 'rejected'] as $terminal) {
            foreach (UploadStatus::caseValues() as $target) {
                self::assertFalse(
                    TransitionGuard::canTransition($terminal, $target, UploadTransitions::MAP),
                    sprintf('%s -> %s must be blocked (terminal).', $terminal, $target),
                );
            }

            self::assertTrue(UploadStatus::from($terminal)->isTerminal());
        }
    }

    public function testSelfTransitionIsAlwaysRejected(): void
    {
        foreach (UploadStatus::caseValues() as $status) {
            self::assertFalse(
                TransitionGuard::canTransition($status, $status, UploadTransitions::MAP),
                sprintf('%s -> %s self-transition must be blocked.', $status, $status),
            );
        }
    }

    public function testVersionReachableStatesExcludeSessionOnlyStages(): void
    {
        // Version rows exist only from `uploaded` onward.
        self::assertNotContains('initiated', UploadTransitions::versionReachableStates());
        self::assertNotContains('uploading', UploadTransitions::versionReachableStates());

        foreach (UploadTransitions::versionReachableStates() as $state) {
            self::assertContains($state, UploadStatus::caseValues());
        }
    }

    public function testAssertValidCaseAcceptsMachineStatesAndRejectsUnknown(): void
    {
        foreach (UploadStatus::caseValues() as $value) {
            TransitionGuard::assertValidCase($value, UploadStatus::caseValues());
        }

        $this->expectException(\InvalidArgumentException::class);
        TransitionGuard::assertValidCase('pending', UploadStatus::caseValues());
    }

    public function testIllegalEdgeThrowsInvalidTransitionException(): void
    {
        $this->expectException(InvalidTransitionException::class);
        TransitionGuard::assert('uploaded', 'ready', UploadTransitions::MAP, 'test');
    }
}
