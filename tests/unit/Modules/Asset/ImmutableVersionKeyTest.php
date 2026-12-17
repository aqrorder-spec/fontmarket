<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Common\Identity\OpaqueId;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Tests\Support\TestCase;

/**
 * Immutable versioning invariants (STR-007): every update mints a NEW
 * version row with a NEW object key; ready-version keys are FROZEN and
 * can never be rewritten; promotion rewrites only a pre-ready
 * quarantined key.
 *
 * @covers STR-002 STR-007
 */
final class ImmutableVersionKeyTest extends TestCase
{
    public function testPromotionMintsAFinalClassKeyDifferentFromTheQuarantineKey(): void
    {
        $quarantineKey = ObjectKey::forStaging(OpaqueId::generate(), 'otf');
        $finalKey = ObjectKey::forFinal(
            \Modules\Asset\Domain\Enums\AssetVisibility::PRIVATE_MASTER,
            OpaqueId::generate(),
            'otf',
        );

        $version = AssetVersion::uploaded(1, 1, $quarantineKey, 7, 'local');
        $promoted = $version->promoteKey($finalKey, 'font/otf', str_repeat('a', 64), 128, null);

        self::assertSame($finalKey->value, $promoted->objectKey->value);
        self::assertNotSame($quarantineKey->value, $promoted->objectKey->value);
        self::assertTrue($promoted->isReady());
        self::assertFalse($promoted->objectKey->isQuarantined());
    }

    public function testReadyVersionKeyIsFrozenForever(): void
    {
        $finalKey = ObjectKey::forFinal(
            \Modules\Asset\Domain\Enums\AssetVisibility::PRIVATE_MASTER,
            OpaqueId::generate(),
            'otf',
        );
        $ready = AssetVersion::uploaded(1, 1, ObjectKey::forStaging(OpaqueId::generate(), 'otf'), 7, 'local')
            ->promoteKey($finalKey, 'font/otf', str_repeat('a', 64), 128, null);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('frozen (STR-007)');

        $ready->promoteKey(
            ObjectKey::forFinal(
                \Modules\Asset\Domain\Enums\AssetVisibility::PRIVATE_MASTER,
                OpaqueId::generate(),
                'otf',
            ),
            'font/otf',
            str_repeat('b', 64),
            129,
            null,
        );
    }

    public function testReadyVersionFactsAreFrozenToo(): void
    {
        $finalKey = ObjectKey::forFinal(
            \Modules\Asset\Domain\Enums\AssetVisibility::DERIVED,
            OpaqueId::generate(),
            'png',
        );
        $ready = AssetVersion::uploaded(1, 1, ObjectKey::forStaging(OpaqueId::generate(), 'png'), 7, 'local')
            ->promoteKey($finalKey, 'image/png', str_repeat('c', 64), 64, null);

        $this->expectException(\LogicException::class);

        $ready->withMeasuredFacts(str_repeat('d', 64), 65, 'image/png');
    }

    public function testOnlyQuarantinedKeysCanPromote(): void
    {
        // A pre-ready version whose key already sits at a final root must
        // not be "promoted" again (keys only move forward, once).
        $finalKey = ObjectKey::forFinal(
            \Modules\Asset\Domain\Enums\AssetVisibility::PUBLIC,
            OpaqueId::generate(),
            'png',
        );
        $uploaded = AssetVersion::uploaded(1, 1, $finalKey, 7, 'local');

        $this->expectException(\LogicException::class);

        $uploaded->promoteKey($finalKey, 'image/png', str_repeat('e', 64), 32, null);
    }

    public function testUpdatePathCreatesANewVersionRowWithANewKey(): void
    {
        // First upload: v1 in quarantine then promoted.
        $v1Staging = ObjectKey::forStaging(OpaqueId::generate(), 'otf');
        $v1Final = ObjectKey::forFinal(
            \Modules\Asset\Domain\Enums\AssetVisibility::PRIVATE_MASTER,
            OpaqueId::generate(),
            'otf',
        );
        $v1 = AssetVersion::uploaded(1, 1, $v1Staging, 7, 'local')
            ->promoteKey($v1Final, 'font/otf', str_repeat('a', 64), 128, null);

        // Update flow: a NEW version row with a NEW staging key (never a
        // rewrite of v1's key), then its own promotion key.
        $v2Staging = ObjectKey::forStaging(OpaqueId::generate(), 'otf');
        $v2Final = ObjectKey::forFinal(
            \Modules\Asset\Domain\Enums\AssetVisibility::PRIVATE_MASTER,
            OpaqueId::generate(),
            'otf',
        );
        $v2 = AssetVersion::uploaded(1, 2, $v2Staging, 7, 'local')
            ->promoteKey($v2Final, 'font/otf', str_repeat('f', 64), 256, null);

        self::assertSame(1, $v1->versionNo);
        self::assertSame(2, $v2->versionNo);
        self::assertNotSame($v1->objectKey->value, $v2->objectKey->value);
        self::assertNotSame($v1Staging->value, $v2Staging->value);
        self::assertCount(0, array_intersect(
            [$v1->objectKey->value, $v1Staging->value],
            [$v2->objectKey->value, $v2Staging->value],
        ), 'No key of the update may reuse any key of the past version (STR-007).');
    }

    public function testVersionRowsCannotExistInSessionOnlyStates(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AssetVersion(
            1,
            1,
            1,
            ObjectKey::forStaging(OpaqueId::generate(), 'otf'),
            UploadStatus::UPLOADING,
            null,
            null,
            null,
            'local',
            null,
            7,
            null,
            null,
        );
    }
}
