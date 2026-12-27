<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

use Modules\Asset\Domain\ValueObjects\FileValidationInput;
use Modules\Asset\Domain\ValueObjects\ValidationInput;
use Modules\Asset\Domain\ValueObjects\ValidationResult;

/**
 * Validation seam (STR-004): size, checksum, MIME/magic-bytes, and the
 * allowed-format list.
 *
 * Two staged checks back the two machine fail paths:
 *   - checkTransport(): size + checksum declared-vs-actual comparison at
 *     upload completion; failure drives `uploading -> failed` (transport
 *     failure, PRD §6.8 fail path).
 *   - validateContent(): MIME/magic-bytes + allowed-format verification at
 *     the validated stage; failure drives `validated -> rejected`
 *     ("integrity/metadata check failed", PRD §6.8 fail path).
 *
 * Implementation: Infrastructure\Adapters\Validation\BasicAssetValidator
 * (configurable rules from Modules\Asset\Config\AssetRules). Swappable seam
 * — the rule SET is deliberately configurable because the PRD names the
 * check dimensions but not the concrete format allowlist (NEEDS_REVIEW:
 * final format list + size ceilings await Product Owner ratification).
 *
 * @covers STR-004
 */
interface AssetValidatorInterface
{
    /** Transport-integrity gate (size/checksum) for the uploading stage. */
    public function checkTransport(ValidationInput $input): ValidationResult;

    /**
     * Content/metadata gate (MIME + magic bytes + allowed formats) for the
     * validated stage. The returned detected extension/content type feed
     * the FINAL object key minted at promotion (STR-002).
     */
    public function validateContent(ValidationInput $input): ValidationResult;

    /**
     * S3-M03 PATH lanes (AST-S3-05/06): the SAME staged gates measured
     * from the object's LOCAL FILE instead of an in-memory string —
     * filesize() stats, hash_file() streams the checksum, a bounded
     * prefix probe reads the magic bytes. The verdict semantics,
     * violation strings, and pass facts are IDENTICAL to the bytes
     * lanes by construction (one shared comparison core).
     */
    public function checkTransportFile(FileValidationInput $input): ValidationResult;

    /** S3-M03 PATH lane of validateContent() — see checkTransportFile()'s contract. */
    public function validateContentFile(FileValidationInput $input): ValidationResult;
}
