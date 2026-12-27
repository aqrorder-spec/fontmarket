<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * S3-M04 (AST-S3-02) CopyObject metadata options — the promotion's
 * metadata-replacement facts (work order §5 S3-M04 illustrative call).
 *
 * The directive defaults to COPY (the S3/AWS semantics of the
 * options-less copy); `replace()` is the named constructor the
 * promotion uses. Every metadata fact is OPTIONAL and NULLABLE: only
 * the SET facts ride the wire — a REPLACE with no facts is still a
 * legal directive-only call.
 *
 * Remote adapters send these as `x-amz-metadata-directive: REPLACE`
 * plus the standard HTTP metadata headers (content-type /
 * content-disposition / cache-control), all inside the SigV4 signed
 * header map (T-S3-014: the canonical request covers EXACTLY the
 * headers on the wire). Local adapters accept the options and stay
 * byte-identical — a filesystem has no object-metadata store (the DB
 * version row remains the metadata authority in the local posture).
 */
final class CopyObjectOptions
{
    public function __construct(
        public readonly MetadataDirective $metadataDirective = MetadataDirective::COPY,
        public readonly ?string $contentType = null,
        public readonly ?string $contentDisposition = null,
        public readonly ?string $cacheControl = null,
    ) {
    }

    /**
     * The metadata-replacement call (S3-M04): the target object is
     * stamped with the caller's validated metadata facts.
     */
    public static function replace(
        ?string $contentType = null,
        ?string $contentDisposition = null,
        ?string $cacheControl = null,
    ): self {
        return new self(
            MetadataDirective::REPLACE,
            $contentType,
            $contentDisposition,
            $cacheControl,
        );
    }

    /**
     * The lowercase HTTP header map for this option set — only the SET
     * metadata facts (an unset fact never rides the wire; the frozen
     * options-less contract sends none of these).
     *
     * @return array<string, string>
     */
    public function metadataHeaders(): array
    {
        $headers = [];

        if ($this->contentType !== null) {
            $headers['content-type'] = $this->contentType;
        }

        if ($this->contentDisposition !== null) {
            $headers['content-disposition'] = $this->contentDisposition;
        }

        if ($this->cacheControl !== null) {
            $headers['cache-control'] = $this->cacheControl;
        }

        return $headers;
    }
}
