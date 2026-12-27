<?php

declare(strict_types=1);

namespace Modules\Delivery\Domain\ValueObjects;

/**
 * The buyer download filename policy (S3-M08 / AST-S3-08; T-S3-027):
 * a SAFE, MEANINGFUL name derived from trusted metadata — the product
 * display name (the joined products row) with the version's own
 * extension — or the server-generated fallback.
 *
 * Normalization pipeline (defense against header injection and path
 * traversal on the CREATOR-supplied display name): ASCII
 * transliteration → quote/control removal → every remaining non
 * [A-Za-z0-9._-] collapsed to '-' → repeats folded → leading/trailing
 * '.-' trimmed → 64-char cap → fallback when empty. The extension runs
 * the same pipeline (lowercased, 'bin' fallback).
 *
 * The result is a flat ASCII token that can never carry CR/LF, NUL,
 * quotes, or path separators — safe for both the Content-Disposition
 * header and the presigned query parameter.
 *
 * @covers S3-M08 (AST-S3-08)
 */
final class DownloadFilenamePolicy
{
    private const BASE_CAP = 64;

    private const FALLBACK_PREFIX = 'fontmarket-asset-';

    private const EXTENSION_FALLBACK = 'bin';

    /**
     * @param ?string $displayName the TRUSTED product display name (joined), when known
     * @param int    $versionId    the version id (the server-generated fallback anchor)
     * @param string $objectKeyExtension the version's own object-key extension
     */
    public static function for(?string $displayName, int $versionId, string $objectKeyExtension): string
    {
        $base = self::normalize($displayName);

        if ($base === '') {
            $base = self::FALLBACK_PREFIX . $versionId;
        }

        $extension = self::normalize(strtolower($objectKeyExtension));

        if ($extension === '' || $extension === 'bin') {
            $extension = self::EXTENSION_FALLBACK;
        }

        return $base . '.' . $extension;
    }

    /** The normalization pipeline (ASCII-safe flat token; '' when nothing safe survives). */
    private static function normalize(?string $input): string
    {
        if ($input === null || trim($input) === '') {
            return '';
        }

        // ASCII transliteration (best effort; on failure the later steps
        // still flatten every remaining non-ASCII byte to '-').
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $input);

        if ($ascii === false || $ascii === '') {
            $ascii = $input;
        }

        // Quotes and control characters are removed ENTIRELY (header
        // injection + NUL safety) — never translated to '-'.
        $stripped = preg_replace('/[\x00-\x1F\x7F"\'`]/', '', $ascii) ?? '';

        // Everything outside the safe set collapses to '-'.
        $dashed = preg_replace('/[^A-Za-z0-9._-]+/', '-', $stripped) ?? '';

        // Fold repeats, drop leading/trailing separators.
        $folded  = preg_replace('/-{2,}/', '-', $dashed) ?? $dashed;
        $trimmed = trim($folded, ".- \t");

        if ($trimmed === '') {
            return '';
        }

        return substr($trimmed, 0, self::BASE_CAP);
    }
}
