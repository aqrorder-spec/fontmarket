<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Validation;

use Modules\Asset\Config\AssetRules;
use Modules\Asset\Domain\Contracts\AssetValidatorInterface;
use Modules\Asset\Domain\ValueObjects\FileValidationInput;
use Modules\Asset\Domain\ValueObjects\ValidationInput;
use Modules\Asset\Domain\ValueObjects\ValidationResult;

/**
 * Configurable rule-based validator (STR-004): size, checksum,
 * MIME/magic-bytes, allowed-format list.
 *
 * Transport gate (checkTransport) runs at upload completion:
 *   - measured size vs declared size (when declared);
 *   - measured SHA-256 vs declared checksum (when declared);
 *   - non-empty bytes + global size ceiling.
 *
 * Content gate (validateContent) runs at the validated stage:
 *   - extension in the allowed-format list;
 *   - magic-byte prefix signature matches the format (when the format has
 *     a reliable signature);
 *   - secondary FourCC signature at its offset when the format declares
 *     one (WebP: RIFF prefix + 'WEBP' at offset 8..11, ADR-0028
 *     ASSET-VAL-002 — the RIFF prefix alone accepts ANY RIFF container
 *     as image/webp);
 *   - detected content type + extension returned for the final object key.
 *
 * The rule set is constructor-injected so tests and owner deployments can
 * swap it without touching code (the PRD names the check dimensions but
 * not the concrete values — see AssetRules NEEDS_REVIEW notes).
 *
 * @covers STR-004 (ADR-0028 ASSET-VAL-001/002)
 */
final class BasicAssetValidator implements AssetValidatorInterface
{
    /**
     * @param array<string, array{magic: list<string>, mime: string, fourcc?: array{offset: int, hex: string}}> $formats
     *        extension => detection facts
     * @param int $maxBytes global size ceiling
     */
    public function __construct(
        private readonly array $formats = AssetRules::FORMATS,
        private readonly int $maxBytes = AssetRules::MAX_UPLOAD_BYTES,
    ) {
    }

    public function checkTransport(ValidationInput $input): ValidationResult
    {
        return $this->transportGate(
            strlen($input->bytes),
            hash('sha256', $input->bytes),
            $input->declaredSizeBytes,
            $input->declaredChecksum,
            $input->declaredContentType,
            $input->extension,
        );
    }

    /**
     * S3-M03 PATH lane (AST-S3-05/06): the transport gate measured from
     * the object's LOCAL FILE — filesize() stats and hash_file() streams
     * the checksum internally (never a whole-body string). Same gate,
     * same wordings, same facts (the shared core below).
     */
    public function checkTransportFile(FileValidationInput $input): ValidationResult
    {
        $size     = $this->sizeOf($input->localPath);
        $checksum = $this->checksumOf($input->localPath);

        return $this->transportGate(
            $size,
            $checksum,
            $input->declaredSizeBytes,
            $input->declaredChecksum,
            $input->declaredContentType,
            $input->extension,
        );
    }

    /**
     * The SHARED transport comparison core (S3-M03): the bytes lane and
     * the file lane feed it identical inputs and get identical verdicts
     * — the wording freeze (CF-02/CF-04 characterization lanes) is
     * anchored here.
     *
     */
    private function transportGate(
        int $size,
        string $checksum,
        ?int $declaredSizeBytes,
        ?string $declaredChecksum,
        ?string $declaredContentType,
        string $extension,
    ): ValidationResult {
        $violations = [];

        if ($size === 0) {
            $violations[] = 'file is empty';
        }

        if ($size > $this->maxBytes) {
            $violations[] = sprintf('size %d bytes exceeds the %d bytes ceiling', $size, $this->maxBytes);
        }

        if ($declaredSizeBytes !== null && $declaredSizeBytes !== $size) {
            $violations[] = sprintf(
                'declared size %d bytes does not match the received %d bytes',
                $declaredSizeBytes,
                $size,
            );
        }

        if ($declaredChecksum !== null) {
            if (! self::isSha256Hex($declaredChecksum)) {
                $violations[] = 'declared checksum is not a SHA-256 hex digest';
            } elseif (strtolower($declaredChecksum) !== $checksum) {
                $violations[] = 'declared checksum does not match the received bytes';
            }
        }

        if ($violations !== []) {
            return ValidationResult::fail($violations);
        }

        return ValidationResult::pass($checksum, $size, $declaredContentType ?? 'application/octet-stream', $extension);
    }

    public function validateContent(ValidationInput $input): ValidationResult
    {
        $violations = [];
        $extension = strtolower($input->extension);
        $size = strlen($input->bytes);
        $checksum = hash('sha256', $input->bytes);

        if ($size === 0) {
            return ValidationResult::fail(['file is empty']);
        }

        if (! isset($this->formats[$extension])) {
            return ValidationResult::fail([
                sprintf('format "%s" is not in the allowed list (%s)', $extension, implode(', ', array_keys($this->formats))),
            ]);
        }

        $format = $this->formats[$extension];

        foreach ($format['magic'] as $hexSignature) {
            if (str_starts_with(strtolower(bin2hex($input->bytes)), strtolower($hexSignature))) {
                // Magic prefix matches; container formats with a declared
                // secondary FourCC must ALSO match it at the declared
                // offset (bytes too short = no match).
                if ($this->fourccMatches($input->bytes, $format)) {
                    // Magic bytes match the declared format's signature.
                    return ValidationResult::pass($checksum, $size, $format['mime'], $extension);
                }
            }
        }

        if ($format['magic'] === []) {
            // No reliable magic bytes for this format (e.g. plain text):
            // extension allowlist is the only check the PRD dimensions allow.
            return ValidationResult::pass($checksum, $size, $format['mime'], $extension);
        }

        $violations[] = sprintf(
            'magic bytes do not match the "%s" format signature',
            $extension,
        );

        return ValidationResult::fail($violations);
    }

    /**
     * S3-M03 PATH lane (AST-S3-05/06): the content gate measured from the
     * object's LOCAL FILE — filesize()/hash_file() facts and a BOUNDED
     * prefix probe for the magic bytes/FourCC (the probe length is the
     * maximum the rule set can ever need: the longest magic prefix and
     * the deepest FourCC offset+length; every other byte stays on disk).
     * Same verdicts, same wordings, same facts as the bytes lane.
     */
    public function validateContentFile(FileValidationInput $input): ValidationResult
    {
        $violations = [];
        $extension  = strtolower($input->extension);
        $size       = $this->sizeOf($input->localPath);
        $checksum   = $this->checksumOf($input->localPath);

        if ($size === 0) {
            return ValidationResult::fail(['file is empty']);
        }

        if (! isset($this->formats[$extension])) {
            return ValidationResult::fail([
                sprintf('format "%s" is not in the allowed list (%s)', $extension, implode(', ', array_keys($this->formats))),
            ]);
        }

        $format = $this->formats[$extension];
        $probe  = $this->probe($input->localPath);

        foreach ($format['magic'] as $hexSignature) {
            if (str_starts_with(strtolower(bin2hex($probe)), strtolower($hexSignature))) {
                // Magic prefix matches; container formats with a declared
                // secondary FourCC must ALSO match it at the declared
                // offset (bytes too short = no match).
                if ($this->fourccMatches($probe, $format)) {
                    // Magic bytes match the declared format's signature.
                    return ValidationResult::pass($checksum, $size, $format['mime'], $extension);
                }
            }
        }

        if ($format['magic'] === []) {
            // No reliable magic bytes for this format (e.g. plain text):
            // extension allowlist is the only check the PRD dimensions allow.
            return ValidationResult::pass($checksum, $size, $format['mime'], $extension);
        }

        $violations[] = sprintf(
            'magic bytes do not match the "%s" format signature',
            $extension,
        );

        return ValidationResult::fail($violations);
    }

    /** Stat the local file's size (0 for unreadable/absent — the empty-file fail path). */
    private function sizeOf(string $localPath): int
    {
        $size = @filesize($localPath);

        return $size === false ? 0 : (int) $size;
    }

    /** Streaming SHA-256 over the local file (hash_file never builds a whole-body string). */
    private function checksumOf(string $localPath): string
    {
        $checksum = @hash_file('sha256', $localPath);

        return $checksum === false ? '' : $checksum;
    }

    /**
     * The bounded magic-byte probe: ONE read of exactly as many leading
     * bytes as the rule set can ever inspect (the longest magic prefix
     * and the deepest FourCC offset+length) — the object's remaining
     * bytes are never touched.
     */
    private function probe(string $localPath): string
    {
        $handle = @fopen($localPath, 'rb');

        if ($handle === false) {
            return '';
        }

        try {
            return (string) fread($handle, $this->probeLength());
        } finally {
            fclose($handle);
        }
    }

    /** @return int the longest prefix the rule set can ever inspect */
    private function probeLength(): int
    {
        $length = 1;

        foreach ($this->formats as $format) {
            foreach ($format['magic'] as $hexSignature) {
                $length = max($length, strlen($hexSignature) / 2);
            }

            if (isset($format['fourcc'])) {
                $length = max($length, (int) $format['fourcc']['offset'] + strlen($format['fourcc']['hex']) / 2);
            }
        }

        return (int) $length;
    }

    /**
     * Secondary FourCC check (ADR-0028 ASSET-VAL-002): formats without a
     * declared fourcc rule pass (none declared); formats WITH a rule only
     * pass when the bytes carry the declared FourCC at the declared offset
     * (a too-short payload cannot contain it and fails).
     *
     * @param array{magic: list<string>, mime: string, fourcc?: array{offset: int, hex: string}} $format
     */
    private function fourccMatches(string $bytes, array $format): bool
    {
        if (! isset($format['fourcc'])) {
            return true;
        }

        $offset = (int) $format['fourcc']['offset'];
        $length = strlen($format['fourcc']['hex']) / 2;

        if (strlen($bytes) < $offset + $length) {
            return false;
        }

        $slice = strtolower(bin2hex(substr($bytes, $offset, $length)));

        return $slice === strtolower($format['fourcc']['hex']);
    }

    private static function isSha256Hex(string $value): bool
    {
        return preg_match('/^[0-9a-f]{64}$/i', $value) === 1;
    }
}
