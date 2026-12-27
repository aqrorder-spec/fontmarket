<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Delivery;

use Modules\Delivery\Domain\ValueObjects\DownloadFilenamePolicy;
use Tests\Support\TestCase;

/**
 * S3-M08 (work order §5; AST-S3-08; T-S3-027): the buyer download
 * filename policy — a safe, meaningful, normalized name derived from
 * trusted metadata. Malicious titles (path traversal, CR/LF header
 * injection, quotes, control chars, overlength, unicode) normalize to
 * flat safe ASCII tokens; the empty result falls back to the
 * server-generated value.
 *
 * @covers S3-M08 (T-S3-027)
 */
final class DownloadFilenamePolicyTest extends TestCase
{
    public function testATrustedProductTitleBecomesTheFilenameWithTheVersionExtension(): void
    {
        $name = DownloadFilenamePolicy::for(
            displayName: 'Beautiful Serif Pro',
            versionId: 55,
            objectKeyExtension: 'zip',
        );

        self::assertSame('Beautiful-Serif-Pro.zip', $name);
    }

    public function testTheExtensionComesFromTheVersionObjectKey(): void
    {
        self::assertSame('Demo.woff2', DownloadFilenamePolicy::for('Demo', 55, 'woff2'));
        self::assertSame('Demo.otf', DownloadFilenamePolicy::for('Demo', 55, 'otf'));
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function maliciousTitlesProvider(): array
    {
        return [
            ['../../etc/passwd', 'etc-passwd'],
            ['..\\..\\evil.exe', 'evil.exe'],
            ["Font\r\nX-Evil: 1", 'FontX-Evil-1'],
            ["Font\x00.bin", 'Font.bin'],
            ['"quoted"; rm -rf', 'quoted-rm-rf'],
            ['<script>alert(1)</script>', 'script-alert-1-script'],
            ["Côte d'Or", 'Cote-dOr'],
        ];
    }

    /**
     * @dataProvider maliciousTitlesProvider
     */
    public function testMaliciousTitlesNormalizeToFlatSafeTokens(string $input, string $expectedBase): void
    {
        $name = DownloadFilenamePolicy::for($input, 55, 'zip');

        self::assertSame($expectedBase . '.zip', $name, sprintf('"%s" must normalize to a flat safe token.', $input));
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1F\r\n"\\\\\/]/', $name);
    }

    public function testOverlengthTitlesAreCapped(): void
    {
        $name = DownloadFilenamePolicy::for(str_repeat('A', 200), 55, 'zip');

        self::assertLessThanOrEqual(64 + strlen('.zip'), strlen($name));
        self::assertStringEndsWith('.zip', $name);
    }

    public function testAnEmptyTitleFallsBackToTheServerGeneratedValue(): void
    {
        self::assertSame('fontmarket-asset-55.zip', DownloadFilenamePolicy::for('', 55, 'zip'));
        self::assertSame('fontmarket-asset-55.zip', DownloadFilenamePolicy::for('   ', 55, 'zip'));
        self::assertSame('fontmarket-asset-55.zip', DownloadFilenamePolicy::for(null, 55, 'zip'));
    }

    public function testAUnknownExtensionNormalizesToo(): void
    {
        self::assertSame('Demo.bin', DownloadFilenamePolicy::for('Demo', 55, 'bin'));
        self::assertSame('Demo.bin', DownloadFilenamePolicy::for('Demo', 55, '../bin'));
    }
}
