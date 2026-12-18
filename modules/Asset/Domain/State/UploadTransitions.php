<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\State;

use Modules\Asset\Domain\Enums\UploadStatus;

/**
 * Allowed-map for the upload lifecycle machine (PRD §6.8; STR-004/STR-006).
 *
 * Keys and values are plain status strings because TransitionGuard works on
 * string keys; drift against UploadStatus is locked by the unit test
 * Tests\Unit\Modules\Asset\UploadStatusTransitionsTest.
 *
 * Machine (PRD §6.8 defines this machine explicitly):
 *   initiated   -> uploading
 *   uploading   -> uploaded | failed
 *   uploaded    -> quarantined
 *   quarantined -> scanning
 *   scanning    -> validated | rejected
 *   validated   -> ready | rejected
 *   ready       -> (terminal)
 *   failed      -> (terminal)
 *   rejected    -> (terminal)
 *
 * STR-006: there is NO edge that reaches `ready` other than
 * `validated -> ready`, so an asset can never become ready before the
 * inspection stage has completed.
 *
 * @covers STR-004 STR-006
 */
final class UploadTransitions
{
    /**
     * @var array<string, list<string>> from-status => [to-status]
     */
    public const MAP = [
        'initiated'   => ['uploading'],
        'uploading'   => ['uploaded', 'failed'],
        'uploaded'    => ['quarantined'],
        'quarantined' => ['scanning'],
        'scanning'    => ['validated', 'rejected'],
        'validated'   => ['ready', 'rejected'],
        'ready'       => [],
        'failed'      => [],
        'rejected'    => [],
    ];

    /**
     * Machine states that may legally appear on an asset_versions row (the
     * version only exists from `uploaded` onward — a version row is never
     * in `initiated`/`uploading`, those are session-only stages).
     *
     * @return list<string>
     */
    public static function versionReachableStates(): array
    {
        return [
            UploadStatus::UPLOADED->value,
            UploadStatus::QUARANTINED->value,
            UploadStatus::SCANNING->value,
            UploadStatus::VALIDATED->value,
            UploadStatus::READY->value,
            UploadStatus::REJECTED->value,
            UploadStatus::FAILED->value,
        ];
    }

    private function __construct()
    {
        // Static state map only; not instantiable.
    }
}
