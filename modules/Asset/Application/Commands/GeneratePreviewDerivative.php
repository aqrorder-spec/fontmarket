<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
use Modules\Asset\Config\AssetRules;
use Modules\Asset\Domain\Contracts\AssetPreviewDerivativeRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetValidatorInterface;
use Modules\Asset\Domain\Contracts\FontToolchainInterface;
use Modules\Asset\Domain\Contracts\ObjectIntentRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetPreviewDerivative;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\AssetVisibility;
use Modules\Asset\Domain\Enums\PreviewDerivativeStatus;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\Exceptions\AssetNotFound;
use Modules\Asset\Domain\ValueObjects\FileValidationInput;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Modules\Asset\Domain\ValueObjects\PreviewPolicy;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Throwable;

/**
 * S3-M06 (work order §5; AST-S3-09): the WOFF2 preview derivative
 * pipeline — ONE idempotent run per (version, kind).
 *
 * The failure matrix (work order §7): "Preview generation failure →
 * Preview unavailable; master remains safe." EVERY failure path
 * (toolchain absent/broken, output rejected by the S3-M05 deep gate,
 * output over the size ceiling, storage write failure) records the
 * SAME row as `unavailable` with a reason — the master row, master
 * object, and the upload's readiness are never at stake, and a later
 * healthy run RECOVERS the same row to `generated`.
 *
 * The master is materialized read-only through the S3-M03 bounded seam
 * (localReadablePath + releaseLocalPath in finally); the output is
 * deep-validated through the S3-M05 gate (a garbage output is never
 * stored); the stored object lands under the derived/ root — never
 * private-master/ — and the row persists the parent linkage +
 * checksum + size + MIME (the derived facts).
 *
 * The policy (PreviewPolicy) can disable binary previews entirely —
 * the row records `disabled`, no object is written; static specimens
 * are the owner's alternative surface.
 *
 * @covers S3-M06
 */
final class GeneratePreviewDerivative
{
    public function __construct(
        private readonly AssetPreviewDerivativeRepositoryInterface $derivatives,
        private readonly AssetVersionRepositoryInterface $versions,
        private readonly StorageAdapterInterface $storage,
        private readonly FontToolchainInterface $toolchain,
        private readonly PreviewPolicy $policy,
        private readonly AssetValidatorInterface $validator,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
        private readonly ?ObjectIntentRepositoryInterface $objectIntents = null,
    ) {
    }

    /**
     * @throws AssetNotFound the version does not exist
     */
    public function handle(int $assetVersionId): AssetPreviewDerivative
    {
        $existing = $this->derivatives->findForVersion($assetVersionId, AssetRules::PREVIEW_DERIVATIVE_KIND);

        // Idempotent: a generated derivative is never regenerated.
        if ($existing !== null && $existing->status === PreviewDerivativeStatus::GENERATED) {
            return $existing;
        }

        $version = $this->versions->findById($assetVersionId)
            ?? throw AssetNotFound::forVersion($assetVersionId);

        if (! $this->policy->binaryEnabled) {
            return $this->record($existing, $version, PreviewDerivativeStatus::DISABLED, null, null, 'binary preview disabled by policy');
        }

        // S3-M13-A (the re-audit's eligibility guard): the USE CASE
        // validates its own eligibility — the candidate query narrowing
        // is efficiency, never the guard. A non-ready version, a
        // source-bundle zip, a pdf/png master, or any non-font extension
        // is refused HERE (recorded unavailable-with-reason — the frozen
        // M06 semantics: the master and the readiness are never at
        // stake, and a later healthy run recovers the same row).
        if ($version->status !== UploadStatus::READY) {
            return $this->record(
                $existing,
                $version,
                PreviewDerivativeStatus::UNAVAILABLE,
                null,
                null,
                'preview requires a ready (promoted) master — the version status is ' . $version->status->value,
            );
        }

        $extension = strtolower($version->objectKey->extension());

        if (! in_array($extension, AssetRules::PREVIEW_SOURCE_EXTENSIONS, true)) {
            return $this->record(
                $existing,
                $version,
                PreviewDerivativeStatus::UNAVAILABLE,
                null,
                null,
                'source format is not preview-eligible (only font binaries are): .' . $extension,
            );
        }

        return $this->generate($existing, $version);
    }

    /**
     * The generation attempt: materialize read-only → subset → deep-gate
     * the output → size ceiling → store → record generated. Any failure
     * records the SAME row as unavailable with the reason.
     */
    private function generate(?AssetPreviewDerivative $existing, AssetVersion $version): AssetPreviewDerivative
    {
        $masterKey = $version->objectKey->value;

        try {
            $masterPath = $this->storage->localReadablePath($masterKey);
        } catch (Throwable $unreadable) {
            return $this->record($existing, $version, PreviewDerivativeStatus::UNAVAILABLE, null, null, 'master unreadable: ' . $this->shortReason($unreadable));
        }

        $targetPath = (string) tempnam(sys_get_temp_dir(), 'fm-s3m06-preview-');

        try {
            try {
                $this->toolchain->generateWoff2Subset($masterPath, $targetPath);
            } catch (Throwable $toolchainFailure) {
                return $this->record($existing, $version, PreviewDerivativeStatus::UNAVAILABLE, null, null, 'toolchain failure: ' . $this->shortReason($toolchainFailure));
            }

            // The S3-M05 deep gate over the toolchain output — a garbage
            // output (magic-matched or not) is never stored.
            $content = $this->validator->validateContentFile(new FileValidationInput(
                localPath: $targetPath,
                declaredSizeBytes: null,
                declaredChecksum: null,
                declaredContentType: null,
                extension: 'woff2',
            ));

            if (! $content->passed) {
                return $this->record($existing, $version, PreviewDerivativeStatus::UNAVAILABLE, null, null, 'toolchain output rejected: ' . implode('; ', $content->violations));
            }

            $outputSize = (int) @filesize($targetPath);

            if ($outputSize > AssetRules::MAX_PREVIEW_BYTES) {
                return $this->record($existing, $version, PreviewDerivativeStatus::UNAVAILABLE, null, null, 'toolchain output exceeds the preview size ceiling');
            }

            $bytes = (string) file_get_contents($targetPath);

            if ($bytes === '' || strlen($bytes) !== $outputSize) {
                return $this->record($existing, $version, PreviewDerivativeStatus::UNAVAILABLE, null, null, 'toolchain output unreadable');
            }

            $derivedKey = ObjectKey::forFinal(AssetVisibility::DERIVED, OpaqueId::generate(), 'woff2');

            // S3-M12 (the orphan-crash-window closure): the durable object
            // INTENT is recorded BEFORE the derived PUT — a crash between
            // the PUT and the committed derivative row leaves the bytes
            // with a DURABLE pending row for the reconciler (grace +
            // reference re-check + the M09 cleanup ledger), never an
            // anonymous orphan. Quiet by construction (the master is
            // never endangered by the preview pipeline, frozen invariant).
            $this->recordIntentQuietly('preview-derivative', $derivedKey->value, (int) $version->id);

            try {
                $this->storage->put($derivedKey->value, $bytes, 'font/woff2');
            } catch (Throwable $writeFailure) {
                // No bytes ever landed — the intent closes with no cleanup
                // material at all.
                $this->markIntentDoneQuietly('preview-derivative', $derivedKey->value);

                return $this->record($existing, $version, PreviewDerivativeStatus::UNAVAILABLE, null, null, 'derived object write failed: ' . $this->shortReason($writeFailure));
            }

            $result = $this->record(
                $existing,
                $version,
                PreviewDerivativeStatus::GENERATED,
                $derivedKey->value,
                hash('sha256', $bytes),
                null,
                $outputSize,
                'font/woff2',
            );

            // S3-M12: the derivative row now references the derived key —
            // the intent row closes as referenced (quiet: a surviving
            // pending row self-heals through the reconciler's re-check).
            $this->markIntentReferencedQuietly('preview-derivative', $derivedKey->value);

            return $result;
        } finally {
            if (is_file($targetPath)) {
                @unlink($targetPath);
            }

            // AST-DC-04 hygiene: the master materialization is released on
            // every path (local adapters no-op — the path is the live object).
            $this->storage->releaseLocalPath($masterPath);
        }
    }

    /**
     * Insert-or-recover the row: the FIRST attempt inserts; later
     * attempts UPDATE the same row (the unique (version, kind) key).
     */
    private function record(
        ?AssetPreviewDerivative $existing,
        AssetVersion $version,
        PreviewDerivativeStatus $status,
        ?string $objectKey,
        ?string $checksum,
        ?string $reason,
        ?int $sizeBytes = null,
        ?string $contentType = null,
    ): AssetPreviewDerivative {
        $row = new AssetPreviewDerivative(
            $existing?->id,
            (int) $version->id,
            AssetRules::PREVIEW_DERIVATIVE_KIND,
            $status,
            $objectKey,
            $checksum,
            $sizeBytes,
            $contentType,
            $reason,
            $existing?->createdAt,
            $this->clock->nowString(),
        );

        $stored = $existing === null ? $this->derivatives->insert($row) : $this->derivatives->update($row);

        $this->audit->record(
            'asset.preview_derivative',
            'asset_version',
            (int) $version->id,
            [
                'asset_id'     => $version->assetId,
                'kind'         => AssetRules::PREVIEW_DERIVATIVE_KIND,
                'status'       => $status->value,
                'object_key'   => $objectKey,
                'user_id'      => $version->uploadedBy,
                'correlation_id' => 'asset:generate-previews',
            ],
        );

        return $stored;
    }

    /** Reasons are VARCHAR(255) — truncate, no secrets ride the row. */
    private function shortReason(Throwable $failure): string
    {
        return mb_substr($failure->getMessage(), 0, 240);
    }

    /**
     * S3-M12: the intent capture (quiet — the preview pipeline's frozen
     * invariant: a ledger failure never becomes a master-path failure).
     */
    private function recordIntentQuietly(string $kind, string $key, int $versionId): void
    {
        try {
            $this->objectIntents?->record($kind, $key, $versionId);
        } catch (Throwable $ledgerFailure) {
            log_message('error', sprintf(
                '[asset] object-intent capture failed for the preview key "%s": %s',
                $key,
                $this->shortReason($ledgerFailure),
            ));
        }
    }

    /** S3-M12: the intent closure markers (quiet, both). */
    private function markIntentReferencedQuietly(string $kind, string $key): void
    {
        try {
            $this->objectIntents?->markReferenced($kind, $key);
        } catch (Throwable $ledgerFailure) {
            log_message('error', sprintf(
                '[asset] object-intent closure failed for the preview key "%s": %s',
                $key,
                $this->shortReason($ledgerFailure),
            ));
        }
    }

    private function markIntentDoneQuietly(string $kind, string $key): void
    {
        try {
            $this->objectIntents?->markDone($kind, $key);
        } catch (Throwable $ledgerFailure) {
            log_message('error', sprintf(
                '[asset] object-intent closure failed for the preview key "%s": %s',
                $key,
                $this->shortReason($ledgerFailure),
            ));
        }
    }
}
