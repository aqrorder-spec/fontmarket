<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Domain\ValueObjects\ValidationInput;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Tests\Support\TestCase;

/**
 * Validator rules (STR-004): size, checksum, MIME/magic-bytes, and the
 * allowed-format list — the two staged gates of BasicAssetValidator.
 *
 * Unit lane (pure rule engine over in-memory bytes; no CI4 dependencies).
 *
 * @covers STR-004
 */
final class BasicAssetValidatorRulesTest extends TestCase
{
    private BasicAssetValidator $validator;

    /** Real sfnt (OTF/TTF) magic bytes + a real zip/PNG/png header set below. */
    private const SFNT_BYTES = "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX"; // S3-M05: a real minimal structure (header + directory + table) - the deep content gate parses it.

    private const ZIP_BYTES = "PK\x03\x04\x0A\x00\x00\x00\x00\x00\x00\x00\x00\x00\x86\xA6\x106\x05\x00\x00\x00\x05\x00\x00\x00\x0A\x00\x00\x00readme.txthelloPK\x01\x02\x1E\x03\x0A\x00\x00\x00\x00\x00\x00\x00\x00\x00\x86\xA6\x106\x05\x00\x00\x00\x05\x00\x00\x00\x0A\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xA4\x81\x00\x00\x00\x00readme.txtPK\x05\x06\x00\x00\x00\x00\x01\x00\x01\x008\x00\x00\x00-\x00\x00\x00\x00\x00"; // S3-M05: a real minimal structure (header + directory + table) - the deep content gate parses it.

    private const PNG_BYTES = "\x89PNG\r\n\x1a\n\x00\x00\x00\x00IHDR";

    private const WEBP_BYTES = "RIFF\x24\x00\x00\x00WEBPVP8 ";

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator = new BasicAssetValidator();
    }

    public function testTransportGatePassesWithMatchingDeclaredFacts(): void
    {
        $result = $this->validator->checkTransport(new ValidationInput(
            bytes: self::SFNT_BYTES,
            declaredSizeBytes: strlen(self::SFNT_BYTES),
            declaredChecksum: hash('sha256', self::SFNT_BYTES),
            declaredContentType: 'font/otf',
            extension: 'otf',
        ));

        self::assertTrue($result->passed);
        self::assertSame(hash('sha256', self::SFNT_BYTES), $result->checksumSha256);
        self::assertSame(strlen(self::SFNT_BYTES), $result->sizeBytes);
    }

    public function testTransportGateFailsOnChecksumMismatch(): void
    {
        $result = $this->validator->checkTransport(new ValidationInput(
            bytes: self::SFNT_BYTES,
            declaredSizeBytes: strlen(self::SFNT_BYTES),
            declaredChecksum: str_repeat('0', 64),
            declaredContentType: null,
            extension: 'otf',
        ));

        self::assertFalse($result->passed);
        self::assertStringContainsString('checksum', implode(' ', $result->violations));
    }

    public function testTransportGateFailsOnDeclaredSizeMismatch(): void
    {
        $result = $this->validator->checkTransport(new ValidationInput(
            bytes: self::SFNT_BYTES,
            declaredSizeBytes: strlen(self::SFNT_BYTES) + 1,
            declaredChecksum: null,
            declaredContentType: null,
            extension: 'otf',
        ));

        self::assertFalse($result->passed);
        self::assertStringContainsString('declared size', implode(' ', $result->violations));
    }

    public function testTransportGateFailsOnEmptyBytes(): void
    {
        $result = $this->validator->checkTransport(new ValidationInput(
            bytes: '',
            declaredSizeBytes: null,
            declaredChecksum: null,
            declaredContentType: null,
            extension: 'otf',
        ));

        self::assertFalse($result->passed);
        self::assertStringContainsString('empty', implode(' ', $result->violations));
    }

    public function testTransportGateEnforcesTheSizeCeiling(): void
    {
        $validator = new BasicAssetValidator(maxBytes: 8);

        $result = $validator->checkTransport(new ValidationInput(
            bytes: self::SFNT_BYTES, // 12 bytes > 8-byte ceiling
            declaredSizeBytes: null,
            declaredChecksum: null,
            declaredContentType: null,
            extension: 'otf',
        ));

        self::assertFalse($result->passed);
        self::assertStringContainsString('ceiling', implode(' ', $result->violations));
    }

    public function testContentGatePassesMatchingMagicBytes(): void
    {
        $cases = [
            ['otf', self::SFNT_BYTES, 'font/otf'],
            ['ttf', self::SFNT_BYTES, 'font/ttf'],
            ['zip', self::ZIP_BYTES, 'application/zip'],
            ['png', self::PNG_BYTES, 'image/png'],
            ['webp', self::WEBP_BYTES, 'image/webp'],
        ];

        foreach ($cases as [$extension, $bytes, $expectedMime]) {
            $result = $this->validator->validateContent(new ValidationInput(
                bytes: $bytes,
                declaredSizeBytes: null,
                declaredChecksum: null,
                declaredContentType: null,
                extension: $extension,
            ));

            self::assertTrue($result->passed, sprintf('%s must pass with matching magic bytes.', $extension));
            self::assertSame($expectedMime, $result->contentType);
            self::assertSame($extension, $result->extension);
        }
    }

    // ------------------------------------------------------------------
    // ADR-0028 (audit ASSET-VAL-001/002 @ a9d1743c)
    // ------------------------------------------------------------------

    /**
     * ASSET-VAL-001: valid OpenType CFF outlines start with 'OTTO'
     * (0x4F54544F) — a real .otf upload the old single-signature rule
     * rejected. Both sfnt versions must pass as otf.
     */
    public function testContentGateAcceptsCffOutlinesOtf(): void
    {
        $cffOtf = "OTTO\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX"; // S3-M05: a real minimal structure (header + directory + table) - the deep content gate parses it.

        foreach ([self::SFNT_BYTES, $cffOtf] as $bytes) {
            $result = $this->validator->validateContent(new ValidationInput(
                bytes: $bytes,
                declaredSizeBytes: null,
                declaredChecksum: null,
                declaredContentType: null,
                extension: 'otf',
            ));

            self::assertTrue($result->passed, 'Both sfnt versions (00010000 + OTTO) must pass as .otf.');
            self::assertSame('font/otf', $result->contentType);
        }
    }

    /**
     * ASSET-VAL-002: the RIFF prefix alone accepts ANY RIFF container
     * (WAV, AVI...) as image/webp — the WEBP FourCC at offset 8..11 is
     * required too.
     */
    public function testContentGateRejectsRiffContainerWithoutWebpFourcc(): void
    {
        $wavBytes = "RIFF\x24\x00\x00\x00WAVEfmt ";

        $result = $this->validator->validateContent(new ValidationInput(
            bytes: $wavBytes,
            declaredSizeBytes: null,
            declaredChecksum: null,
            declaredContentType: null,
            extension: 'webp',
        ));

        self::assertFalse($result->passed, 'A RIFF/WAV payload must not pass as webp on the RIFF prefix alone.');
        self::assertStringContainsString('magic bytes', implode(' ', $result->violations));
    }

    /** ASSET-VAL-002 (short-payload guard): RIFF + fewer than 12 bytes cannot carry the FourCC and fails. */
    public function testContentGateRejectsTruncatedRiffPayloadAsWebp(): void
    {
        $result = $this->validator->validateContent(new ValidationInput(
            bytes: 'RIFF',
            declaredSizeBytes: null,
            declaredChecksum: null,
            declaredContentType: null,
            extension: 'webp',
        ));

        self::assertFalse($result->passed, 'A 4-byte RIFF-only payload cannot satisfy the WEBP FourCC rule.');
    }

    /** ASSET-VAL-002: the documented positive form — RIFF + WEBP at offset 8 passes. */
    public function testContentGateAcceptsWellFormedWebp(): void
    {
        $result = $this->validator->validateContent(new ValidationInput(
            bytes: self::WEBP_BYTES,
            declaredSizeBytes: null,
            declaredChecksum: null,
            declaredContentType: null,
            extension: 'webp',
        ));

        self::assertTrue($result->passed);
        self::assertSame('image/webp', $result->contentType);
    }

    public function testContentGateRejectsFormatOutsideTheAllowlist(): void
    {
        $result = $this->validator->validateContent(new ValidationInput(
            bytes: self::SFNT_BYTES,
            declaredSizeBytes: null,
            declaredChecksum: null,
            declaredContentType: 'font/otf',
            extension: 'exe',
        ));

        self::assertFalse($result->passed);
        self::assertStringContainsString('not in the allowed list', implode(' ', $result->violations));
    }

    public function testContentGateRejectsMagicByteMismatch(): void
    {
        // PNG bytes declared as an OTF: extension allowlisted, signature
        // mismatch -> rejected (STR-004: MIME/magic-bytes check).
        $result = $this->validator->validateContent(new ValidationInput(
            bytes: self::PNG_BYTES,
            declaredSizeBytes: null,
            declaredChecksum: null,
            declaredContentType: 'font/otf',
            extension: 'otf',
        ));

        self::assertFalse($result->passed);
        self::assertStringContainsString('magic bytes', implode(' ', $result->violations));
    }

    public function testContentGateAllowsFormatsWithoutReliableMagicBytes(): void
    {
        // Plain text has no signature: the extension allowlist is the gate.
        $result = $this->validator->validateContent(new ValidationInput(
            bytes: "readme body copy\n",
            declaredSizeBytes: null,
            declaredChecksum: null,
            declaredContentType: 'text/plain',
            extension: 'txt',
        ));

        self::assertTrue($result->passed);
        self::assertSame('txt', $result->extension);
    }

    public function testContentGateFailsOnEmptyBytes(): void
    {
        $result = $this->validator->validateContent(new ValidationInput(
            bytes: '',
            declaredSizeBytes: null,
            declaredChecksum: null,
            declaredContentType: null,
            extension: 'otf',
        ));

        self::assertFalse($result->passed);
    }

    public function testRuleSetIsConfigurable(): void
    {
        // Owner/test-deployable rule sets without code changes (the PRD
        // names dimensions, not values — NEEDS_REVIEW on the defaults).
        $strict = new BasicAssetValidator(formats: ['otf' => ['magic' => ['00010000'], 'mime' => 'font/otf']]);

        $allowed = $strict->validateContent(new ValidationInput(
            bytes: self::SFNT_BYTES,
            declaredSizeBytes: null,
            declaredChecksum: null,
            declaredContentType: null,
            extension: 'otf',
        ));
        self::assertTrue($allowed->passed);

        $denied = $strict->validateContent(new ValidationInput(
            bytes: self::PNG_BYTES,
            declaredSizeBytes: null,
            declaredChecksum: null,
            declaredContentType: null,
            extension: 'png',
        ));
        self::assertFalse($denied->passed);
    }
}
