<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Common\Identity\OpaqueId;
use InvalidArgumentException;
use Modules\Asset\Domain\Enums\AssetVisibility;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Tests\Support\TestCase;

/**
 * Object key opacity invariants (STR-002; PRD §14.1 L5: keys must not be
 * guessable and client filenames never become the final key).
 *
 * @covers STR-002
 */
final class ObjectKeyOpacityTest extends TestCase
{
    public function testStagingKeyShapeIsRootSlashOpaqueDotExt(): void
    {
        $key = ObjectKey::forStaging(OpaqueId::generate(), 'otf');

        self::assertMatchesRegularExpression(
            '#^quarantine-staging/[0-9A-Za-z]{22}\.otf$#',
            $key->value,
        );
        self::assertSame('quarantine-staging', $key->root());
        self::assertSame('otf', $key->extension());
        self::assertTrue($key->isQuarantined());
    }

    public function testFinalKeysLandUnderTheFinalClassRoots(): void
    {
        $cases = [
            AssetVisibility::PUBLIC->value => 'public',
            AssetVisibility::PRIVATE_MASTER->value => 'private-master',
            AssetVisibility::DERIVED->value => 'derived',
        ];

        foreach ($cases as $case => $root) {
            $class = AssetVisibility::from($case);
            $key = ObjectKey::forFinal($class, OpaqueId::generate(), 'zip');

            self::assertSame($root, $key->root(), sprintf('Class %s must map to root %s.', $case, $root));
            self::assertFalse($key->isQuarantined());
        }
    }

    public function testClientFilenamesNeverAppearInAnyKey(): void
    {
        // The constructors take extension tokens and OpaqueIds ONLY — there
        // is no code path that accepts a filename. Defensive assertions:
        $malicious = '../../etc/passwd.otf';

        $staging = ObjectKey::forStaging(OpaqueId::generate(), 'otf');
        $final = ObjectKey::forFinal(AssetVisibility::PRIVATE_MASTER, OpaqueId::generate(), 'otf');

        self::assertStringNotContainsString('passwd', $staging->value);
        self::assertStringNotContainsString('passwd', $final->value);
        self::assertStringNotContainsString('..', $staging->value . $final->value);

        // A client filename cannot be smuggled through the extension token:
        // non-alphanumerics are impossible via the constructor contract
        // (the regex would reject any key containing them).
        $this->expectException(InvalidArgumentException::class);

        ObjectKey::fromString('private-master/' . $malicious);
    }

    public function testQuarantineStagingCannotBeUsedAsAFinalClass(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ObjectKey::forFinal(AssetVisibility::QUARANTINE_STAGING, OpaqueId::generate(), 'otf');
    }

    public function testKeysAreUniquePerMintedOpaqueId(): void
    {
        // 22 base62 chars from a CSPRNG — collisions are astronomically
        // unlikely; assert practical uniqueness over a sane sample.
        $keys = [];

        for ($i = 0; $i < 500; $i++) {
            $keys[ObjectKey::forStaging(OpaqueId::generate(), 'otf')->value] = true;
        }

        self::assertCount(500, $keys);
    }

    public function testMalformedKeysAreRejectedOnRehydration(): void
    {
        foreach ([
            'no-root',
            'public/short.ext',
            'public/not-an-opaque-id.otf',
            '/leading-slash/1234567890123456789012.otf',
            'public/1234567890123456789012',
            'public/1234567890123456789012.OTF',
            '../escape/1234567890123456789012.otf',
        ] as $bad) {
            try {
                ObjectKey::fromString($bad);
                $rejected = false;
            } catch (InvalidArgumentException) {
                $rejected = true;
            }

            self::assertTrue($rejected, sprintf('Key "%s" must be rejected.', $bad));
        }
    }

    public function testExtensionTokensAreCaseSensitiveLowercaseOnly(): void
    {
        // Extension normalization is the caller's (command) contract; the
        // VO enforces the shape — uppercase must fail.
        $this->expectException(InvalidArgumentException::class);

        ObjectKey::forStaging(OpaqueId::generate(), 'OTF');
    }
}
