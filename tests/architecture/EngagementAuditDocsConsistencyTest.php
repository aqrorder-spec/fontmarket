<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Tests\Support\TestCase;

/**
 * Guardrail (STOREFRONT FM-ST-13, Batch E — engagement-status ledger/matrix
 * reconciliation): every audit surface that asserts an implementation
 * status must match the code reality. The Engagement module is ACTIVATED
 * (ADR-0026, 2026-12-23) and CI-VERIFIED; no audit book may present it
 * as an inert post-MVP placeholder with no code, and the superseded
 * dispositions must carry explicit SUPERSEDED -> ADR-0026 markers.
 *
 * The drift class this lane locks out: a book citing a module state that
 * code has already superseded (the 2026-12-22 activation batch wrote no
 * ledger rows, so seven surfaces kept the "inert placeholder" vocabulary
 * for a module that had shipped).
 *
 * Static invariant assertions over the CSVs (parsed with fgetcsv, which
 * doubles as the CSV well-formedness re-parse guard) and the marked docs —
 * no line numbers, no timing.
 *
 * @covers STOREFRONT re-audit §FM-ST-13 / ADR-0026 activation
 */
final class EngagementAuditDocsConsistencyTest extends TestCase
{
    private const MODULE_FLOW_CSV = ROOTPATH . 'docs/audit/MODULE-FLOW-ACCEPTANCE.csv';
    private const FLOW_MATRIX_CSV = ROOTPATH . 'docs/audit/flow/FLOW-TEST-MATRIX.csv';
    private const AUDIT_README = ROOTPATH . 'docs/audit/README.md';
    private const SDD_LEDGER = ROOTPATH . 'docs/SDD_LEDGER.md';
    private const MEMORY = ROOTPATH . 'docs/MEMORY.md';
    private const COMPLETION_MATRIX = ROOTPATH . 'docs/audit/MODULE-COMPLETION-MATRIX.md';
    private const MODULE_README = ROOTPATH . 'modules/Engagement/README.md';

    /** Vocabulary that may only describe a DESIGNED placeholder, never the activated module. */
    private const STALE_VOCABULARY = ['inert placeholder', 'no code exists', 'post-mvp'];

    /**
     * @return array<int, array<string, string>>
     */
    private function csvRows(string $path): array
    {
        $handle = fopen($path, 'rb');
        assert(is_resource($handle));

        $rows   = [];
        $header = null;

        while (($row = fgetcsv($handle)) !== false) {
            $row = array_map(static fn (string $field): string => trim($field), $row);

            if ($header === null) {
                $header = $row;

                continue;
            }

            $rows[] = array_combine($header, array_pad(array_values($row), count($header), ''));
        }

        fclose($handle);

        return $rows;
    }

    public function testModuleFlowAcceptanceCsvMatchesActivatedEngagementReality(): void
    {
        // WO Phase 7 (2026-12-31, §10.1): the flow matrix migrated to the work
        // order's nineteen-column contract — the module column is now
        // `module/domain` and the tier vocabulary is the WO §1.3 set (CI_PASS
        // = test path + green CI run cited at an exact SHA). Same guard, the
        // work order's vocabulary.
        $engagement = array_values(
            array_filter($this->csvRows(self::MODULE_FLOW_CSV), static fn (array $r): bool => ($r['module/domain'] ?? '') === 'Engagement'),
        );

        $this->assertGreaterThanOrEqual(7, count($engagement), 'The activated Engagement module must carry live flow rows, not a single placeholder row');

        $verified = array_filter($engagement, static fn (array $r): bool => ($r['evidence_tier'] ?? '') === 'CI_PASS');
        $this->assertGreaterThanOrEqual(7, count($verified), 'Every live Engagement flow row must be CI_PASS (test path + green CI run cited at an exact SHA — WO §1.3 vocabulary)');

        foreach ($engagement as $row) {
            $blob = strtolower(implode(' | ', $row));

            foreach (self::STALE_VOCABULARY as $needle) {
                $this->assertStringNotContainsString($needle, $blob, sprintf('Engagement flow row "%s" still carries the superseded placeholder vocabulary ("%s")', $row['flow'] ?? '?', $needle));
            }

            $this->assertStringNotContainsString('follow', strtolower($row['flow'] ?? ''), sprintf('Engagement flow row "%s" must not claim the social-follow capability — it is outside ADR-0026 scope by design', $row['flow'] ?? '?'));

            foreach (array_filter(explode(';', $row['test_path'] ?? '')) as $testPath) {
                $testPath = trim($testPath);

                if ($testPath === '' || ! str_starts_with($testPath, 'tests/')) {
                    continue;
                }

                $this->assertFileExists(ROOTPATH . $testPath, sprintf('Engagement flow row "%s" cites a test path that must exist on disk: %s', $row['flow'] ?? '?', $testPath));
            }
        }
    }

    public function testFlowTestMatrixCsvMatchesActivatedEngagementReality(): void
    {
        $engagement = array_values(
            array_filter($this->csvRows(self::FLOW_MATRIX_CSV), static fn (array $r): bool => ($r['Area'] ?? '') === 'Engagement'),
        );

        $this->assertGreaterThanOrEqual(3, count($engagement), 'The flow matrix must carry the live wishlist + review rows (the social-follow honesty row may be a third)');

        $live = array_filter($engagement, static fn (array $r): bool => trim($r['Test file'] ?? '') !== '');
        $this->assertGreaterThanOrEqual(2, count($live), 'The live wishlist + review matrix rows must cite their test files');

        foreach ($live as $row) {
            $this->assertStringContainsString('VERIFIED-CI', $row['CI run/status'] ?? '', sprintf('Engagement matrix row "%s" must cite the VERIFIED-CI evidence', $row['Scenario'] ?? '?'));
            $this->assertSame('agent', $row['Owner'] ?? '', sprintf('Engagement matrix row "%s" is agent-verified code — the owner (scope) responsibility ended with the ADR-0026 activation', $row['Scenario'] ?? '?'));

            foreach (array_filter(explode('<br>', $row['Test file'] ?? '')) as $testPath) {
                $testPath = trim($testPath);

                $this->assertNotSame('', $testPath);
                $this->assertFileExists(ROOTPATH . $testPath, sprintf('Engagement matrix row "%s" cites a test path that must exist on disk: %s', $row['Scenario'] ?? '?', $testPath));
            }
        }

        foreach ($engagement as $row) {
            $blob = strtolower(implode(' | ', $row));

            $this->assertStringNotContainsString('inert placeholder', $blob, sprintf('Engagement matrix row "%s" still carries the superseded placeholder vocabulary', $row['Scenario'] ?? '?'));

            if (trim($row['Test file'] ?? '') === '') {
                $this->assertStringContainsString('adr-0026', $blob, sprintf('The test-less Engagement matrix row "%s" must carry the explicit outside-ADR-0026-scope reason, not the old placeholder disposition', $row['Scenario'] ?? '?'));
            }
        }
    }

    public function testSupersededDispositionsAreMarked(): void
    {
        $readme = (string) file_get_contents(self::AUDIT_README);
        $this->assertStringContainsString('Engagement (implementation audit status: MISSING)', $readme, 'The historical disposition heading must be preserved as history');
        $disposition = $this->section($readme, '## Engagement (implementation audit status');
        $this->assertNotNull($disposition);
        $this->assertStringContainsString('SUPERSEDED', (string) $disposition, 'The audit README Engagement disposition must carry an explicit SUPERSEDED marker pointing at ADR-0026');
        $this->assertStringContainsString('ADR-0026', (string) $disposition);

        $memory = (string) file_get_contents(self::MEMORY);
        $lesson = $this->lineContaining($memory, 'Post-MVP placeholders are N/A');
        $this->assertNotNull($lesson);
        $this->assertStringContainsString('SUPERSEDED', (string) $lesson, 'The MEMORY placeholder lesson must mark its Engagement application superseded by ADR-0026');
        $this->assertStringContainsString('ADR-0026', (string) $lesson);

        $ledger = (string) file_get_contents(self::SDD_LEDGER);
        $risk = $this->lineContaining($ledger, 'Scope creep toward post-MVP');
        $this->assertNotNull($risk);
        $this->assertStringContainsString('ADR-0026', (string) $risk, 'The SDD risk-register Engagement cell must reference the superseding ADR-0026 activation');
        $this->assertStringContainsString('SUPERSEDED', (string) $risk);
        $this->assertStringContainsString('ADR-0026', $this->lineContaining($ledger, '| ADR-0026 |') ?? '', 'The SDD decision log must carry the ADR-0026 row (added by the Batch E reconciliation)');

        $moduleReadme = (string) file_get_contents(self::MODULE_README);
        $this->assertStringContainsString('ACTIVE', $moduleReadme, 'The module README stays the ACTIVE anchor of the reconciliation');
        $this->assertStringContainsString('ADR-0026', $moduleReadme);
    }

    public function testModuleCompletionMatrixMatchesActivation(): void
    {
        $matrix = (string) file_get_contents(self::COMPLETION_MATRIX);

        $summaryRow = $this->lineStarting($matrix, '| Engagement |');
        $this->assertNotNull($summaryRow, 'The completion matrix 18-module summary table must still carry its Engagement row');
        $this->assertStringNotContainsString('N/A — POST-MVP', (string) $summaryRow, 'The summary-table Engagement row must no longer present the module as a post-MVP placeholder (§2.18 says CI-VERIFIED)');
        $this->assertStringContainsString('CI-VERIFIED', (string) $summaryRow);
        $this->assertStringContainsString('ADR-0026', (string) $summaryRow);

        $counts = $this->lineContaining($matrix, 'CI-VERIFIED = ');
        $this->assertNotNull($counts);
        $this->assertStringContainsString('CI-VERIFIED = 18', (string) $counts, 'The matrix counts line must count the activated Engagement module (17 in-MVP + 1 activated)');
    }

    /**
     * @return string|null
     */
    private function section(string $document, string $headingMarker)
    {
        $start = strpos($document, $headingMarker);

        if ($start === false) {
            return null;
        }

        $end = strpos($document, "\n## ", $start + strlen($headingMarker));

        return substr($document, $start, $end === false ? null : $end - $start);
    }

    /**
     * @return string|null
     */
    private function lineContaining(string $document, string $needle)
    {
        foreach (explode("\n", $document) as $line) {
            if (str_contains($line, $needle)) {
                return $line;
            }
        }

        return null;
    }

    /**
     * @return string|null
     */
    private function lineStarting(string $document, string $prefix)
    {
        foreach (explode("\n", $document) as $line) {
            if (str_starts_with($line, $prefix)) {
                return $line;
            }
        }

        return null;
    }
}
