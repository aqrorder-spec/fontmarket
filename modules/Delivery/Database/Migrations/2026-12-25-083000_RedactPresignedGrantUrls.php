<?php

declare(strict_types=1);

namespace Modules\Delivery\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * AST-DC-07 (Asset–S3 Distributed Consistency audit, batch C — audit
 * prompt item DEL-002): redact the presigned URLs already persisted in
 * `download_grants.url`.
 *
 * The presigned URL is a BEARER credential until its (short) TTL expires,
 * and the column stored it raw — surviving in the database long after
 * the URL's useful life, exposed on any DB read/backup/leak. Nothing ever
 * READ the column (redemption resolves from object_key; the buyer's
 * redirect target rides TemporaryAccess in-process only), so the stored
 * value was pure credential-at-rest exposure.
 *
 * RequestDownload (batch C) stops writing the column — new grant rows
 * carry delivery_mode + expires_at only. THIS migration redacts the
 * historical rows: data-only (no DDL), so the migration-gate table
 * manifest and the schema contract fingerprints are untouched.
 *
 * Deliberately IRREVERSIBLE: down() is a documented no-op — a credential
 * redaction must not be reconstructable from the migration history.
 *
 * @covers STR-008 STR-009
 */
final class RedactPresignedGrantUrls extends Migration
{
    public function up(): void
    {
        // Data-only UPDATE: every historical presigned URL becomes NULL.
        // The column itself stays (nullable, read-hydrated for row shape)
        // — the delivery_mode + expires_at columns already carry the
        // grant's audit shape.
        $this->db->table('download_grants')
            ->where('url IS NOT NULL')
            ->update(['url' => null]);
    }

    public function down(): void
    {
        // Intentional NO-OP: the redaction is one-way by design. Restoring
        // expired bearer credentials (from where?) would re-create exactly
        // the exposure this migration removes.
    }
}
