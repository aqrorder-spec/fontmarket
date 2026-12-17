<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Validation;

use Modules\Asset\Config\AssetRules;
use Modules\Asset\Domain\Contracts\AssetValidatorInterface;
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
 *   - detected content type + extension returned for the final object key.
 *
 * The rule set is constructor-injected so tests and owner deployments can
 * swap it without touching code (the PRD names the check dimensions but
 * not the concrete values — see AssetRules NEEDS_REVIEW notes).
 *
 * @covers STR-004
 */
final class BasicAssetValidator implements AssetValidatorInterface
{
    /**
     * @param array<string, array{magic: list<string>, mime: string}> $formats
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
        $violations = [];
        $size = strlen($input->bytes);
        $checksum = hash('sha256', $input->bytes);

        if ($size === 0) {
            $violations[] = 'file is empty';
        }

        if ($size > $this->maxBytes) {
            $violations[] = sprintf('size %d bytes exceeds the %d bytes ceiling', $size, $this->maxBytes);
        }

        if ($input->declaredSizeBytes !== null && $input->declaredSizeBytes !== $size) {
            $violations[] = sprintf(
                'declared size %d bytes does not match the received %d bytes',
                $input->declaredSizeBytes,
                $size,
            );
        }

        if ($input->declaredChecksum !== null) {
            if (! self::isSha256Hex($input->declaredChecksum)) {
                $violations[] = 'declared checksum is not a SHA-256 hex digest';
            } elseif (strtolower($input->declaredChecksum) !== $checksum) {
                $violations[] = 'declared checksum does not match the received bytes';
            }
        }

        if ($violations !== []) {
            return ValidationResult::fail($violations);
        }

        return ValidationResult::pass($checksum, $size, $input->declaredContentType ?? 'application/octet-stream', $input->extension);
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
                // Magic bytes match the declared format's signature.
                return ValidationResult::pass($checksum, $size, $format['mime'], $extension);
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

    private static function isSha256Hex(string $value): bool
    {
        return preg_match('/^[0-9a-f]{64}$/i', $value) === 1;
    }
}
