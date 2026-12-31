<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Tests\Support\TestCase;

/**
 * Guardrail (PM-RIDER-02 / ledger-sweep A1, the PM3-CAT-08 class): every
 * file under modules/ that opens a database transaction with the raw
 * `->transBegin(` primitive must also read `->transStatus(` — either the
 * kernel's AtomicTransaction::run carries the boundary (its effects/
 * commit phases check the poison flag; ADR-0029), or a deliberately
 * manual boundary (the raced-arm/restart shapes — Engagement's ten
 * commands, Identity's DatabaseProvider, Payment's SettlePaymentSucceeded)
 * checks the flag itself before committing.
 *
 * The class this locks out (PM3-CAT-08, proven in the PM3-REM-01 RED):
 * CI4's `transCommit()` does NOT honor the poisoned flag — in the default
 * posture a silently failed statement (a failed write recorded on
 * transStatus without an exception) COMMITS its partial writes. A bare
 * begin/commit pair is therefore a silent-partial-write hazard for every
 * money and lifecycle table it spans.
 *
 * The gate states what it counts (inventory §13 discrepancy 2): a CALL of
 * `->transBegin(` in code (prose mentions in docblocks/comments do not
 * count — Payment/Application/Exceptions/SettlementFailure.php documents
 * the arms without calling the primitive), scanned over every .php file
 * under modules/, requiring a same-file `->transStatus(` read or an
 * `AtomicTransaction` usage. The honest count at the RED: 29 files
 * (Asset 2 · Catalog 22 · Checkout 2 · License 2 · Order 1) — the
 * ledger-sweep's historical "42" carried a looser criterion (Engagement
 * reads transStatus 10/10; the Identity infra file reads it; one docblock
 * false positive; the reconciliation is recorded in the batch plan).
 *
 * @covers PM-RIDER-02 A1 / PM3-CAT-08
 */
final class NoBareTransactionTest extends TestCase
{
    private const SCAN_DIR = ROOTPATH . 'modules';

    public function testNoModuleFileOpensABareTransaction(): void
    {
        $bare     = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::SCAN_DIR, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $content = (string) file_get_contents($file->getPathname());

            if (! str_contains($content, '->transBegin(')) {
                continue; // no transaction opened by this file
            }

            if (str_contains($content, '->transStatus(') || str_contains($content, 'AtomicTransaction')) {
                continue; // guarded: the kernel carries it, or the manual boundary reads the flag
            }

            $bare[] = substr($file->getPathname(), (int) strlen(ROOTPATH));
        }

        sort($bare);

        $this->assertSame(
            [],
            $bare,
            "Files opening a raw ->transBegin( without a ->transStatus( read or the AtomicTransaction kernel "
            . '(a silently failed statement COMMITS through the bare primitive — PM3-CAT-08):' . "\n"
            . implode("\n", $bare),
        );
    }
}
