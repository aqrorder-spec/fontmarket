<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Tests\Support\TestCase;

/**
 * Guardrail (ERN-5, external audit P1-2): Application-layer read models —
 * the per-module "Application/Queries" classes — must not issue SQL of
 * their own. Raw database access (`db()` helper, model factories,
 * connection handles) belongs to Infrastructure repositories; the
 * Application layer orchestrates contracts only (ARCHITECTURE.md layering).
 *
 * Static token scan (same house style as NoSideEffectsInViewTest); the
 * runtime-query dimension of the audit finding is covered by the spy-based
 * regression gates (AssetQueryBatchReadsTest, PublicCatalogDetailBudgetTest).
 *
 * Scope note (SDD_LEDGER session 4): Application *Commands* may orchestrate
 * transactions (e.g. RequestDownload's single-transaction grant+event
 * append) — the audit finding targets read-model Queries specifically.
 *
 * @covers PRD §27.2 rule 3 (explicit projections, layered reads)
 */
final class NoRawDbCallsInApplicationQueriesTest extends TestCase
{
    private const SCAN_GLOB = ROOTPATH . 'modules/*/Application/Queries/*.php';

    /** @var array<string, string> forbidden token => label */
    private const FORBIDDEN = [
        'db()'          => 'db() helper call',
        'db()->'        => 'db() helper chain',
        'model('        => 'model() factory call',
        '->db'          => 'connection handle use',
        'prefixTable('  => 'raw table-prefix assembly',
        'query('        => 'raw query() statement',
    ];

    public function testApplicationQueriesIssueNoSqlOfTheirOwn(): void
    {
        $violations = [];
        $files      = glob(self::SCAN_GLOB) ?: [];

        $this->assertNotEmpty($files, 'Application query classes must exist for the guard to scan');

        foreach ($files as $file) {
            $content = (string) file_get_contents($file);

            foreach (self::FORBIDDEN as $needle => $label) {
                if (str_contains($content, $needle)) {
                    $violations[] = sprintf('%s: %s (%s)', $file, $label, $needle);
                }
            }
        }

        $this->assertSame([], $violations, "Application queries must stay SQL-free:\n" . implode("\n", $violations));
    }
}
