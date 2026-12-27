<?php

declare(strict_types=1);

namespace Modules\Asset\Config;

/**
 * Validation/scanning rule set for the Asset module (STR-004/STR-006).
 *
 * Plain module-local config class (NOT a CI4 ConfigNamespaced config() file
 * — those live in app/Config per the shared-file hard rule). The
 * BasicAssetValidator and NoopAssetScanner consume this through their
 * constructors; tests construct ad-hoc rule sets.
 *
 * NEEDS_REVIEW (PRD-silent specifics awaiting Product Owner ratification):
 *   - exact allowed-format list (font formats + image/marketing formats);
 *   - per-format size ceilings (single global ceiling here);
 *   - session TTL for incomplete uploads (STR-005 groundwork);
 *   - the kind allowlist mirrors PRD §6.8's own purpose vocabulary
 *     (font files / source bundle / readme / license attachment /
 *     buyer download files / cover / preview image / gallery /
 *     marketing assets) — taxonomy confirmation pending.
 *
 * @covers STR-004 STR-005 STR-006
 */
final class AssetRules
{
    /**
     * Global max upload size in bytes (256 MiB default). Per-format
     * ceilings are PRD-silent — single ceiling until ratified.
     */
    public const MAX_UPLOAD_BYTES = 268435456;

    /**
     * Upload session TTL in seconds (24h default): incomplete sessions
     * past this age are purge material (STR-005 incomplete-upload
     * cleanup groundwork; the lifecycle job is owner-deployed).
     */
    public const SESSION_TTL_SECONDS = 86400;

    /**
     * S3-M04 (AST-S3-02): metadata policy stamped on promoted FINAL
     * objects (the CopyObjectOptions::replace facts).
     *
     * - disposition 'attachment': nothing renders inline until an
     *   APPROVED preview surface exists (inline is preview-only per the
     *   work order §3.4; S3-M06/M07 refine the public/derived policy);
     *   buyer downloads are attachments by definition.
     * - cache 'private, max-age=0, must-revalidate': the conservative
     *   private-master posture (immutable public-derivative caching is
     *   the S3-M07 CDN decision, never the master default).
     */
    public const FINAL_OBJECT_DISPOSITION = 'attachment';

    public const FINAL_OBJECT_CACHE_CONTROL = 'private, max-age=0, must-revalidate';

    /**
     * S3-M05 safe-package caps (deep archive gate):
     *
     * NEEDS_REVIEW (PRD-silent specifics awaiting Product Owner
     * ratification, the same posture as the format list):
     *   - entry-count ceiling per archive;
     *   - aggregate DECLARED uncompressed-size ceiling (decided from
     *     the central directory BEFORE any extraction — a bomb never
     *     inflates);
     *   - per-entry compression-ratio ceiling (the classic 100:1
     *     hardening bound; stored entries are 1:1).
     */
    public const MAX_ARCHIVE_ENTRIES = 1024;

    public const MAX_ARCHIVE_UNCOMPRESSED_BYTES = 1073741824;

    public const MAX_ARCHIVE_COMPRESSION_RATIO = 100;

    /**
     * S3-M06 preview-derivative policy (NEEDS_REVIEW, PRD-silent — the
     * owner gates):
     *   - PREVIEW_DERIVATIVE_KIND: the derivative vocabulary (one row
     *     per version per kind, the unique key);
     *   - PREVIEW_BINARY_ENABLED: binary previews stay INERT until the
     *     owner pins a toolchain AND approves the delivery surface
     *     (S3-M07); disabled -> static specimens are the alternative;
     *   - PREVIEW_TOOLCHAIN_BINARY: the pinned WOFF2 toolchain seam
     *     ("select/pin maintained font toolchain and license" — an
     *     owner decision; null in every default posture incl. CI);
     *   - MAX_PREVIEW_BYTES: the output size ceiling (the pipeline never
     *     ferries an unbounded toolchain output).
     */
    public const PREVIEW_DERIVATIVE_KIND = 'woff2-subset';

    public const PREVIEW_BINARY_ENABLED = false;

    public const PREVIEW_TOOLCHAIN_BINARY = null;

    public const MAX_PREVIEW_BYTES = 5242880;

    /**
     * S3-M13-A: the preview-eligible SOURCE formats — the font-family
     * subset of the FORMATS allowlist (a source-bundle zip, a pdf/png
     * master, or any non-font extension is NEVER preview material at
     * the use-case guard, whatever the candidate query did). The
     * font-family members mirror FORMATS' font-binary block — keep the
     * two in sync when the format list is ratified (NEEDS_REVIEW).
     *
     * @var list<string>
     */
    public const PREVIEW_SOURCE_EXTENSIONS = ['otf', 'ttf', 'woff', 'woff2'];

    /**
     * S3-M13-C: the WOFF2 subprocess controls (NEEDS_REVIEW, the
     * PRD-silent specifics): the wall-clock deadline that terminates a
     * hung toolchain, and the captured-output cap (stdout+stderr — a
     * ranting toolchain never fills the worker's memory; the capture
     * rides failure messages with an explicit truncated marker).
     */
    public const PREVIEW_TOOLCHAIN_TIMEOUT_SECONDS = 60;

    public const PREVIEW_TOOLCHAIN_MAX_CAPTURED_OUTPUT_BYTES = 65536;

    /**
     * S3-M09 durable cleanup policy (AST-S3-07; NEEDS_REVIEW, the
     * PRD-silent specifics): the retry ceiling before the dead-letter
     * state, and the exponential backoff cap (2^n hours, capped daily).
     */
    public const CLEANUP_MAX_ATTEMPTS = 5;

    public const CLEANUP_BACKOFF_CAP_SECONDS = 86400;

    /**
     * S3-M12 orphan-reconciliation policy (AST-S3-07's complete half;
     * NEEDS_REVIEW, PRD-silent): the grace window a pending object
     * intent must age past before the reconciler treats it as orphan
     * material — comfortably beyond any in-flight copy/transaction
     * window and their retries (an hour vs seconds), so a live
     * promotion/preview pipeline is never mistaken for a crash.
     */
    public const OBJECT_INTENT_GRACE_SECONDS = 3600;

    /**
     * S3-M15 (the work order §8.2): the cleanup-job LEASE window — how
     * long a claimed row stays invisible to other workers before the
     * lease expires and the row recovers through the same claim CAS
     * (a crashed worker's row is never lost). Comfortably beyond any
     * single delete's runtime (minutes vs seconds); NEEDS_REVIEW,
     * PRD-silent.
     */
    public const CLEANUP_LEASE_SECONDS = 300;

    /**
     * S3-M07 (AST-S3-03): the CROSS-FIELD visibility policy — one
     * server-side map from the trusted upload kind to the allowed final
     * classes. The private kinds (the paid master material) can ONLY be
     * private-master; the display kinds are the public/derived family.
     * Invalid combinations fail closed at the intent boundary (the
     * creator never gets to pick a public class for a paid font).
     * NEEDS_REVIEW: the exact kind-class matrix is PRD-silent.
     *
     * @var array<string, list<string>>
     */
    public const KIND_FINAL_CLASSES = [
        'font-file'          => ['private-master'],
        'source-bundle'       => ['private-master'],
        'buyer-download'      => ['private-master'],
        'readme'              => ['private-master'],
        'license-attachment'  => ['private-master'],
        'cover'               => ['public', 'derived'],
        'preview-image'       => ['public', 'derived'],
        'gallery-image'       => ['public', 'derived'],
        'marketing-asset'     => ['public', 'derived'],
    ];

    /**
     * S3-M07 preview delivery policy (NEEDS_REVIEW, PRD-silent):
     * - PREVIEW_DELIVERY_MIME: the served derivative MIME (work order
     *   §3.2 'Content-Type: font/woff2');
     * - PREVIEW_CACHE_CONTROL: immutable long cache for the
     *   content-addressed PUBLIC derivative ONLY (work order §3.4 — the
     *   master's private posture from S3-M04 is untouched);
     * - the CORS allowlist is env-configured (ASSET.PREVIEW_CORS_ORIGINS,
     *   comma-separated; default EMPTY = the deny-all cross-origin
     *   posture — the owner configures the storefront/CDN origins; no
     *   wildcard by default).
     */
    public const PREVIEW_DELIVERY_MIME = 'font/woff2';

    public const PREVIEW_CACHE_CONTROL = 'public, max-age=31536000, immutable';

    /** @var list<string> */
    public const PREVIEW_CORS_ALLOWED_ORIGINS = [];

    /**
     * Allowed formats: extension => detection facts.
     *
     * - 'magic'  : hex-prefix signatures (empty = no reliable magic bytes,
     *              extension allowlist only — flagged in findings);
     * - 'mime'   : canonical content type persisted on the version row;
     * - 'fourcc' : optional SECONDARY signature at a fixed byte offset
     *              (container formats whose magic prefix alone is too weak
     *              — e.g. WebP: 'RIFF' + 'WEBP' at offset 8, ADR-0028
     *              ASSET-VAL-002).
     *
     * Font binaries carry the sfnt/wOFF/wOF2 signatures; 'otf' accepts
     * BOTH sfnt versions — 0x00010000 (TrueType outlines) and 'OTTO'
     * 0x4F54544F (CFF outlines, ASSET-VAL-001) — per the OpenType spec;
     * container and image formats follow their spec signatures. The woff2
     * signature is 0x774F4632 ('wOF2', W3C WOFF 2.0) — the S3-M05 RED run
     * (52119150673) caught the previous 0x774F3232 ('wO22') typo that no
     * real WOFF2 file could ever match, so the corrected magic is part of
     * this batch.
     */
    public const FORMATS = [
        // Font binaries (paid master material — STR-001 private class)
        'otf'   => ['magic' => ['00010000', '4F54544F'], 'mime' => 'font/otf'],
        'ttf'   => ['magic' => ['00010000'], 'mime' => 'font/ttf'],
        'woff'  => ['magic' => ['774F4646'], 'mime' => 'font/woff'],
        'woff2' => ['magic' => ['774F4632'], 'mime' => 'font/woff2'],
        // Packaging / docs
        'zip'   => ['magic' => ['504B0304'], 'mime' => 'application/zip'],
        'pdf'   => ['magic' => ['25504446'], 'mime' => 'application/pdf'],
        'txt'   => ['magic' => [], 'mime' => 'text/plain'],
        // Public-class preview/marketing images
        'png'   => ['magic' => ['89504E47'], 'mime' => 'image/png'],
        'jpg'   => ['magic' => ['FFD8FF'], 'mime' => 'image/jpeg'],
        'webp'  => ['magic' => ['52494646'], 'mime' => 'image/webp', 'fourcc' => ['offset' => 8, 'hex' => '57454250']],
    ];

    /**
     * Asset kind vocabulary (PRD §6.8 purposes; display + scoping only).
     */
    public const KINDS = [
        'font-file',
        'source-bundle',
        'readme',
        'license-attachment',
        'buyer-download',
        'cover',
        'preview-image',
        'gallery-image',
        'marketing-asset',
    ];

    /**
     * @return list<string> allowed extensions
     */
    public static function allowedExtensions(): array
    {
        return array_keys(self::FORMATS);
    }

    /**
     * @return array<string, array{magic: list<string>, mime: string, fourcc?: array{offset: int, hex: string}}>
     */
    public static function formats(): array
    {
        return self::FORMATS;
    }
}
