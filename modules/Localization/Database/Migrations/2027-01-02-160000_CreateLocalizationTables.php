<?php

declare(strict_types=1);

namespace Modules\Localization\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Localization module schema (D06-BUILD-01, 2027-01-02; DEC-022 ratified:
 * admin-managed immutable FX snapshots — the LOC-001 control).
 *
 * ONE table: fx_rate_snapshots — append-only, operator-entered mid-rate
 * snapshots (the documented reference: Bank Indonesia; NO external rate
 * API — zero credentials, DEC-022's own text). There is no UPDATE path
 * anywhere in the module: supersession is a NEW row with a later
 * valid_from (the rate-lock resolve order), which is exactly what the
 * UNIQUE key pins.
 *
 *   fx_rate_snapshots:
 *     id            BIGINT UNSIGNED AI PK
 *     source        VARCHAR(64)   the operator's source label (the DEC-022
 *                                   documented-reference discipline)
 *     base_currency CHAR(3)       closed set IDR/USD (ADR-0024; validated
 *                                   server-side by SupportedCurrencies)
 *     quote_currency CHAR(3)
 *     rate_scaled   BIGINT UNSIGNED  the rate × 10^10, EXACT integer
 *                                   (PRD §6.9 no-float; the Money
 *                                   discipline applied to the rate itself —
 *                                   DECIMAL columns would ride SQLite
 *                                   NUMERIC affinity into REAL float loss;
 *                                   a scaled integer is exact on every
 *                                   engine)
 *     valid_from    DATETIME      the operator-entered effective window
 *     valid_until   DATETIME NULL NULL = effective until superseded
 *     recorded_by   INT FK → users.id (RESTRICT; the standing posture —
 *                                   no ON DELETE CASCADE anywhere)
 *     created_at    DATETIME
 *
 *   UNIQUE(source, base_currency, quote_currency, valid_from) — the
 *     natural key: one rate per source/pair/window-open.
 *   KEY(base_currency, quote_currency, valid_from) — the resolver's
 *     lookup shape (freshest effective row per pair).
 *
 * The locale half (DEC-023) needs NO persistence in this slice:
 * negotiation + formatting are pure services over the closed {id, en}
 * set; the locale_messages catalog table ships with the first
 * catalog-consuming surface (no dead schema — the plan's own rule).
 *
 * PK/FK audit (the standing mandate): ONE table added (79 → 80, the
 * 19th standalone module root); one FK added (101 → 102, RESTRICT);
 * one unique + one lookup index; no PK, no FK, no table elsewhere
 * touched. The schema contract rides v7 → v8 by script.
 *
 * @covers LOC-001 DEC-022 DEC-023
 */
final class CreateLocalizationTables extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'source' => [
                // Operator's source label, e.g. 'admin-bi-midrate'
                // (the DEC-022 documented-reference discipline).
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'base_currency' => [
                // Closed set IDR/USD (ADR-0024) — CHAR(3) ISO-4217.
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'quote_currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'rate_scaled' => [
                // rate × 10^10, exact integer (PRD §6.9: no floats — a
                // DECIMAL column would ride SQLite NUMERIC affinity into
                // REAL float loss; the scaled integer is exact on both
                // engines, the Money discipline applied to the rate).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'valid_from' => [
                'type' => 'DATETIME',
            ],
            'valid_until' => [
                // NULL = effective until superseded (the operator owns the
                // window — no TTL invented; DEC-022's own text).
                'type'  => 'DATETIME',
                'null'  => true,
            ],
            'recorded_by' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['source', 'base_currency', 'quote_currency', 'valid_from']);
        $this->forge->addKey(['base_currency', 'quote_currency', 'valid_from']);
        $this->forge->addForeignKey('recorded_by', 'users', 'id');
        $this->forge->createTable('fx_rate_snapshots');
    }

    public function down(): void
    {
        $this->forge->dropTable('fx_rate_snapshots', true);
    }
}
