<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Modules\Asset\Domain\ValueObjects\FileValidationInput;
use Modules\Asset\Domain\ValueObjects\ValidationInput;
use Tests\Support\TestCase;

/**
 * S3-M03 (work order §5; AST-S3-06): the validator's PATH lanes —
 * `checkTransportFile()` / `validateContentFile()` measure size
 * (filesize) + checksum (hash_file streams internally) + magic bytes
 * (a BOUNDED prefix probe) from a LOCAL FILE instead of a whole-body
 * string, with verdict semantics IDENTICAL to the frozen bytes lanes.
 *
 * The drift-lock lanes run BOTH lanes over the SAME material and
 * require identical verdicts, identical violation strings, and
 * identical pass facts — the two lanes cannot diverge.
 *
 * @covers S3-M03 (AST-S3-06, STR-004)
 */
final class ValidatorFileLanesTest extends TestCase
{
    /** @var array<string, string> format extension => sample bytes */
    private const MATERIALS = [
        'ttf'  => "\x00\x01\x00\x00\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX",
        'otf'  => "OTTO\x00\x01\x00\x10\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x00\x1C\x00\x00\x004HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX",
        'woff' => "wOFF\x00\x00\x00\x01\x00\x00\x00t\x00\x01\x00\x00\x00\x00\x00P\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00head\x00\x00\x00@\x00\x00\x004\x00\x00\x004\x00\x00\x00\x00HeadTableDataForTheMinimalSfntFontFixturePayloadXXXX",
        'zip'  => "PK\x03\x04\x0A\x00\x00\x00\x00\x00\x00\x00\x00\x00\x86\xA6\x106\x05\x00\x00\x00\x05\x00\x00\x00\x0A\x00\x00\x00readme.txthelloPK\x01\x02\x1E\x03\x0A\x00\x00\x00\x00\x00\x00\x00\x00\x00\x86\xA6\x106\x05\x00\x00\x00\x05\x00\x00\x00\x0A\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xA4\x81\x00\x00\x00\x00readme.txtPK\x05\x06\x00\x00\x00\x00\x01\x00\x01\x008\x00\x00\x00-\x00\x00\x00\x00\x00",
        'webp' => "RIFF\x00\x00\x00\x00WEBPVP8-image-payload",
        'txt'  => 'plain text has no magic bytes at all',
    ];

    private BasicAssetValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator = new BasicAssetValidator();
    }

    private function materialize(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fm-s3m03-val-');

        file_put_contents($path, $bytes);

        return $path;
    }

    // ----------------------------------------------------------------
    // Drift-lock: the file lanes MUST match the bytes lanes
    // ----------------------------------------------------------------

    public function testCheckTransportFileMatchesTheBytesLaneOnTheSameMaterial(): void
    {
        foreach (self::MATERIALS as $extension => $bytes) {
            $path = $this->materialize($bytes);

            $bytesLane = $this->validator->checkTransport(new ValidationInput(
                bytes: $bytes,
                declaredSizeBytes: null,
                declaredChecksum: hash('sha256', $bytes),
                declaredContentType: null,
                extension: $extension,
            ));

            $fileLane = $this->validator->checkTransportFile(new FileValidationInput(
                localPath: $path,
                declaredSizeBytes: null,
                declaredChecksum: hash('sha256', $bytes),
                declaredContentType: null,
                extension: $extension,
            ));

            self::assertSame($bytesLane->passed, $fileLane->passed, "transport pass drift for {$extension}");
            self::assertSame($bytesLane->violations, $fileLane->violations, "transport violation drift for {$extension}");
            self::assertSame($bytesLane->checksumSha256, $fileLane->checksumSha256, "transport checksum drift for {$extension}");
            self::assertSame($bytesLane->sizeBytes, $fileLane->sizeBytes, "transport size drift for {$extension}");

            unlink($path);
        }
    }

    public function testValidateContentFileMatchesTheBytesLaneOnTheSameMaterial(): void
    {
        foreach (self::MATERIALS as $extension => $bytes) {
            $path = $this->materialize($bytes);

            $bytesLane = $this->validator->validateContent(new ValidationInput(
                bytes: $bytes,
                declaredSizeBytes: null,
                declaredChecksum: null,
                declaredContentType: null,
                extension: $extension,
            ));

            $fileLane = $this->validator->validateContentFile(new FileValidationInput(
                localPath: $path,
                declaredSizeBytes: null,
                declaredChecksum: null,
                declaredContentType: null,
                extension: $extension,
            ));

            self::assertSame($bytesLane->passed, $fileLane->passed, "content pass drift for {$extension}");
            self::assertSame($bytesLane->violations, $fileLane->violations, "content violation drift for {$extension}");
            self::assertSame($bytesLane->checksumSha256, $fileLane->checksumSha256, "content checksum drift for {$extension}");
            self::assertSame($bytesLane->sizeBytes, $fileLane->sizeBytes, "content size drift for {$extension}");
            self::assertSame($bytesLane->contentType, $fileLane->contentType, "content type drift for {$extension}");
            self::assertSame($bytesLane->extension, $fileLane->extension, "detected extension drift for {$extension}");

            unlink($path);
        }
    }

    // ----------------------------------------------------------------
    // Failure wordings (identical to the frozen bytes-lane strings)
    // ----------------------------------------------------------------

    public function testAnEmptyFileFailsTheTransportGate(): void
    {
        $path = $this->materialize('');

        $result = $this->validator->checkTransportFile(new FileValidationInput($path, null, null, null, 'otf'));

        self::assertFalse($result->passed);
        self::assertSame(['file is empty'], $result->violations, 'The empty-file wording is byte-identical to the bytes lane.');

        unlink($path);
    }

    public function testACeilingBreachFailsTheTransportGate(): void
    {
        $bytes = str_repeat('C', 64);
        $path  = $this->materialize($bytes);

        $validator = new BasicAssetValidator(maxBytes: 63);

        $result = $validator->checkTransportFile(new FileValidationInput($path, null, null, null, 'otf'));

        self::assertFalse($result->passed);
        self::assertSame(
            ['size 64 bytes exceeds the 63 bytes ceiling'],
            $result->violations,
            'The ceiling wording is byte-identical to the bytes lane.',
        );

        unlink($path);
    }

    public function testDeclaredMismatchesAreReportedIdentically(): void
    {
        $bytes = str_repeat('D', 48);
        $path  = $this->materialize($bytes);

        $result = $this->validator->checkTransportFile(new FileValidationInput(
            $path,
            declaredSizeBytes: 47,
            declaredChecksum: str_repeat('0', 64),
            declaredContentType: null,
            extension: 'otf',
        ));

        self::assertFalse($result->passed);
        self::assertSame(
            [
                'declared size 47 bytes does not match the received 48 bytes',
                'declared checksum does not match the received bytes',
            ],
            $result->violations,
            'The mismatch wordings are byte-identical to the bytes lane.',
        );

        unlink($path);
    }

    public function testAWrongMagicSignatureFailsTheContentGate(): void
    {
        $path = $this->materialize('not-a-ttf-magic-signature-at-all');

        $result = $this->validator->validateContentFile(new FileValidationInput($path, null, null, null, 'ttf'));

        self::assertFalse($result->passed);
        self::assertSame(
            ['magic bytes do not match the "ttf" format signature'],
            $result->violations,
            'The magic-failure wording is byte-identical to the bytes lane.',
        );

        unlink($path);
    }

    public function testTheWebpFourccIsCheckedFromTheFile(): void
    {
        $good = $this->materialize("RIFF\x00\x00\x00\x00WEBPVP8-payload");
        $bad  = $this->materialize("RIFF\x00\x00\x00\x00WRNGVP8-payload");

        $goodResult = $this->validator->validateContentFile(new FileValidationInput($good, null, null, null, 'webp'));
        $badResult  = $this->validator->validateContentFile(new FileValidationInput($bad, null, null, null, 'webp'));

        self::assertTrue($goodResult->passed, 'A RIFF+WEBP container passes from the file lane.');
        self::assertFalse($badResult->passed, 'A RIFF container WITHOUT the WEBP FourCC fails (ASSET-VAL-002).');
        self::assertSame(['magic bytes do not match the "webp" format signature'], $badResult->violations);

        unlink($good);
        unlink($bad);
    }
}
