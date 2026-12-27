<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * Storage adapter seam (PRD §12.1 ObjectStorageInterface abstraction;
 * STR-001/STR-002/STR-003/STR-007).
 *
 * Object keys are ALWAYS "<visibility-root>/<opaque-id>.<ext>" values
 * minted server-side via Common\Identity\OpaqueId (STR-002) — adapters
 * receive keys, they never construct them from client input.
 *
 * Implementations:
 *   - LocalFilesystemAdapter (default; writes under
 *     writable/uploads/assets/<root>/...) — private-by-construction for
 *     STR-001 in the dev posture because writable/ is never web-served;
 *     the production private posture is the S3 adapter's bucket config
 *     (Block Public Access + IAM least privilege, owner-deployed).
 *   - S3PresignedAdapterInterface (STR-003 seam — presigned upload/download;
 *     no AWS SDK dependency in this branch, see the interface docblock).
 *
 * @covers STR-001 STR-002 STR-003 STR-007
 */
interface StorageAdapterInterface
{
    /** Adapter/bucket identifier persisted on asset_versions.storage_bucket. */
    public function bucketName(): string;

    /**
     * Write bytes at the object key. NOT idempotent by contract, but a key
     * written by put() is only ever a quarantine staging key or a fresh
     * final key — ready-version keys are never re-put (STR-007).
     */
    public function put(string $objectKey, string $bytes, string $contentType): void;

    /** Read the bytes at the key (null when missing). */
    public function get(string $objectKey): ?string;

    public function exists(string $objectKey): bool;

    /** Remove the object (quarantine/cleanup flows; missing keys are OK). */
    public function delete(string $objectKey): void;

    /**
     * Copy an object to a NEW key (quarantine -> final promotion, STR-007:
     * the source stays intact).
     *
     * Without options the target KEEPS the source object's metadata (the
     * AWS CopyObject COPY default — the frozen legacy contract; the
     * S3-M02 seal posture). With CopyObjectOptions::replace() (S3-M04,
     * AST-S3-02) the target object is STAMPED with the caller's
     * validated metadata: remote adapters send
     * `x-amz-metadata-directive: REPLACE` plus the Content-Type /
     * Content-Disposition / Cache-Control headers on the copy request,
     * every one of them inside the SigV4 canonical request (the
     * canonical request covers EXACTLY the headers on the wire). Local
     * adapters have no object-metadata store — they accept the options
     * and the copy stays byte-identical (the DB version row remains the
     * metadata authority in the local posture).
     */
    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void;

    /**
     * Materialize the object as a locally readable file and return its
     * absolute path (validators/scanners read bytes through this seam;
     * remote adapters download to a temp file — cleanup is the caller's).
     */
    public function localReadablePath(string $objectKey): string;

    /**
     * Release a path obtained from localReadablePath() once the caller is
     * done reading it (AST-DC-04): adapters that MATERIALIZED a temp copy
     * delete it; adapters whose path is the live object no-op. Callers
     * wrap scanner/validator reads in try/finally over this seam — the
     * caller must never unlink() on its own (for local adapters the path
     * IS the object).
     */
    public function releaseLocalPath(string $path): void;

    /**
     * STREAM the object's bytes into a caller-owned writable stream
     * (S3-M03, AST-S3-05): the object NEVER becomes a whole-body PHP
     * string in this worker — remote adapters stream the transfer into
     * the destination; local adapters copy the file in bounded chunks.
     *
     * A MISSING object fails closed (the localReadablePath contract:
     * StorageAdapterException::missingObject — never get()'s nullable).
     *
     * The optional in-flight byte cap aborts the transfer when the object
     * proves larger than the cap — an INDETERMINATE size (a HEAD that
     * answered null) can never overflow the caller (the typed
     * StorageSizeCapExceededException surfaces).
     *
     * @param resource $destination caller-owned writable stream
     *
     * @throws StorageAdapterException missing object, remote failure, or the typed in-flight cap abort
     */
    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void;

    /**
     * Object size in bytes WITHOUT reading the bytes (AST-DC-06): local
     * adapters stat the file; remote adapters HEAD the object. Null when
     * the object is missing (or the size is indeterminate) — the caller
     * falls back to its own read path. Guards that need a size BEFORE a
     * full read (the proxied-stream byte cap) resolve through this seam
     * instead of loading unbounded objects into memory first.
     */
    public function sizeBytes(string $objectKey): ?int;

    /**
     * Presigned short-TTL URL for the key + HTTP method, or NULL when the
     * adapter cannot presign (LocalFilesystemAdapter — app-mediated/proxied
     * posture). Presigned URLs are BEARER credentials until expiry — see
     * EntitlementQueryInterface docblock cautions (PRD §6.8).
     */
    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string;
}
