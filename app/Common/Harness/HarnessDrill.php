<?php

declare(strict_types=1);

namespace Common\Harness;

use Common\Contracts\EmailSenderInterface;
use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Modules\Asset\Domain\Enums\ScanVerdict;
use Modules\Asset\Domain\ValueObjects\ScanSubject;
use Modules\Asset\Infrastructure\Adapters\Scanning\ScannerUnavailable;
use Throwable;

/**
 * Local-integration harness drill runner (wave 4 Batch C): the owner-side
 * MinIO/ClamAV/Mailpit drills (docs/runbooks/LOCAL-INTEGRATION-HARNESS.md)
 * executed through the app's OWN adapter seams — the same code the
 * production flows run, so a green drill is evidence about the CONFIGURED
 * environment, not about a parallel test harness.
 *
 *   storage — put + read-back + delete + VERIFIED ABSENCE of a probe
 *             object through the configured storage adapter (local or
 *             S3/MinIO; under the harness this proves the SigV4 path
 *             against MinIO). The probe key is minted in the
 *             server-minted object-key shape (^[a-z0-9-]+/
 *             [0-9A-Za-z]{22}\.[a-z0-9]{1,8}$ — the contract BOTH
 *             built-in adapters validate before any I/O; HARN-01) and
 *             the drill NEVER reports PASS on an unverified deletion
 *             — cleanup runs on every path once the put was attempted
 *             and its outcome is part of the verdict (HARN-02);
 *   scanner — the EICAR test bytes must be REJECTED and the clean probe
 *             bytes PASSED through the configured scanner (clamd
 *             posture); an unreachable clamd is a FAIL, never a skip —
 *             the fail-closed policy itself is under drill;
 *   mail    — a probe email through the SMTP transport (Mailpit under
 *             the harness) — accepted/rejected is the verdict.
 *
 * Reporting is deliberately plain: PASS/FAIL/SKIP + a one-line detail per
 * drill; a FAIL is an exit-1 condition for the CLI shell. A SKIP is an
 * honest "nothing configured to drill here" (e.g. scanner posture is
 * noop, or email.SMTPHost is empty) — it NEVER masquerades as success
 * and NEVER fails a run that configured nothing to drill.
 *
 * No business policy is decided here (AGENT-RULES TBD protection): the
 * drill's own probe bytes, keys, and addresses are operational test
 * data only.
 */
final class HarnessDrill
{
    public const STORAGE = 'storage';

    public const SCANNER = 'scanner';

    public const MAIL = 'mail';

    public function __construct(
        private readonly StorageAdapterInterface $storage,
        private readonly AssetScannerInterface $scanner,
        private readonly string $scannerSelection,
        private readonly EmailSenderInterface $mailer,
        private readonly bool $smtpConfigured,
    ) {
    }

    /**
     * @return array<string, array{status: string, detail: string}>
     */
    public function drill(): array
    {
        return [
            self::STORAGE => $this->storageDrill(),
            self::SCANNER => $this->scannerDrill(),
            self::MAIL    => $this->mailDrill(),
        ];
    }

    /**
     * Put + read-back + delete + verified absence through the
     * configured adapter. The probe bytes are random per run (no fixture
     * coupling to a previous drill).
     *
     * Verdict rules (HARN-01 + HARN-02):
     *   - the probe key MUST satisfy the adapters' public key contract
     *     (a malformed key means the drill never tested the adapter);
     *   - cleanup is attempted on EVERY path once put was attempted —
     *     a partial write may have landed the probe object;
     *   - a primary failure (put refused / read-back failure / mismatch)
     *     is FAIL, and the cleanup outcome is appended — never masked,
     *     never replacing the primary;
     *   - a round-trip is only PASS when the deletion is VERIFIED (the
     *     object is absent afterwards) — an unverified deletion is
     *     FAIL, never a false-green PASS.
     *
     * @return array{status: string, detail: string}
     */
    private function storageDrill(): array
    {
        $key   = 'harness/' . bin2hex(random_bytes(11)) . '.txt';
        $bytes = 'fontmarket-harness-probe ' . microtime(true) . ' ' . bin2hex(random_bytes(4));

        $primary = null;
        $read    = null;

        try {
            $this->storage->put($key, $bytes, 'text/plain');
        } catch (Throwable $failure) {
            $primary = sprintf('storage adapter refused the drill (%s): %s', get_class($this->storage), $failure->getMessage());
        }

        if ($primary === null) {
            try {
                $read = $this->storage->get($key);
            } catch (Throwable $failure) {
                $primary = sprintf('read-back failed before cleanup: %s', $failure->getMessage());
            }
        }

        // Cleanup ALWAYS attempted once put was attempted (a partial
        // write may have landed the probe; a get() failure above must
        // not orphan it either).
        $cleanup = $this->verifyCleanup($key);

        $cleanupNote = $cleanup === null
            ? ''
            : sprintf(' — cleanup also failed (%s)', $cleanup);

        if ($primary !== null) {
            return [
                'status' => 'FAIL',
                'detail' => $primary . $cleanupNote,
            ];
        }

        if ($read !== $bytes) {
            return [
                'status' => 'FAIL',
                'detail' => sprintf('read-back mismatch for key %s (put %d bytes, got %s)', $key, strlen($bytes), $read === null ? 'null' : strlen((string) $read) . ' bytes') . $cleanupNote,
            ];
        }

        if ($cleanup !== null) {
            return [
                'status' => 'FAIL',
                'detail' => sprintf('object round-trip OK but cleanup NOT verified for key %s (%s) — the drill never reports PASS on an unverified deletion', $key, $cleanup),
            ];
        }

        return [
            'status' => 'PASS',
            'detail' => sprintf('object round-trip OK (put/read-back/delete-verified, %d bytes, key %s)', strlen($bytes), $key),
        ];
    }

    /**
     * Delete the probe and VERIFY the absence. Returns null when the
     * cleanup is clean, or a short failure reason (delete threw /
     * object survived / the exists() check itself failed) — the caller
     * folds it into the verdict (never a full PASS when non-null).
     */
    private function verifyCleanup(string $key): ?string
    {
        try {
            $this->storage->delete($key);
        } catch (Throwable $failure) {
            return sprintf('delete threw (%s)', $failure->getMessage());
        }

        try {
            if ($this->storage->exists($key)) {
                return 'object still present after delete';
            }
        } catch (Throwable $failure) {
            return sprintf('post-delete exists() check failed (%s)', $failure->getMessage());
        }

        return null;
    }

    /**
     * The EICAR test bytes must be REJECTED, the clean probe PASSED —
     * through the CONFIGURED scanner under the clamd posture (the drill
     * target). Other scanner postures skip (nothing real to drill).
     *
     * The EICAR test string is assembled from parts so the literal
     * signature never sits verbatim in the source tree (antivirus
     * scanners on developer machines must not flag the repository
     * itself). Reference: https://secure.eicar.org/eicar.com.txt
     *
     * @return array{status: string, detail: string}
     */
    private function scannerDrill(): array
    {
        if ($this->scannerSelection !== 'clamd') {
            return [
                'status' => 'SKIP',
                'detail' => sprintf('scanner posture is "%s" — the ClamAV drill applies to the clamd posture (asset.scanner=clamd)', $this->scannerSelection),
            ];
        }

        $eicar = $this->eicarTestBytes();
        $clean = 'fontmarket-clean-probe ' . bin2hex(random_bytes(8));

        $infectedPath = (string) tempnam(sys_get_temp_dir(), 'fm-eicar-');
        $cleanPath    = (string) tempnam(sys_get_temp_dir(), 'fm-clean-');

        try {
            file_put_contents($infectedPath, $eicar);
            file_put_contents($cleanPath, $clean);

            try {
                $infectedOutcome = $this->scanner->scan(new ScanSubject(
                    stagingPath: $infectedPath,
                    objectKey: 'harness/eicar-probe.txt',
                    checksumSha256: null,
                    sizeBytes: strlen($eicar),
                    contentType: 'text/plain',
                ));
                $cleanOutcome = $this->scanner->scan(new ScanSubject(
                    stagingPath: $cleanPath,
                    objectKey: 'harness/clean-probe.txt',
                    checksumSha256: null,
                    sizeBytes: strlen($clean),
                    contentType: 'text/plain',
                ));
            } catch (ScannerUnavailable $unavailable) {
                return [
                    'status' => 'FAIL',
                    'detail' => sprintf('clamd unreachable mid-drill (the fail-closed policy under drill): %s', $unavailable->getMessage()),
                ];
            }

            $infectedRejected = $infectedOutcome->verdict === ScanVerdict::REJECTED;
            $cleanPassed    = $cleanOutcome->verdict === ScanVerdict::PASSED;

            if ($infectedRejected && $cleanPassed) {
                return [
                    'status' => 'PASS',
                    'detail' => sprintf('EICAR probe REJECTED ("%s") and clean probe PASSED through %s', $infectedOutcome->findings, get_class($this->scanner)),
                ];
            }

            return [
                'status' => 'FAIL',
                'detail' => sprintf('verdict mismatch: EICAR probe -> %s (expected rejected), clean probe -> %s (expected passed)', $infectedOutcome->verdictValue(), $cleanOutcome->verdictValue()),
            ];
        } catch (Throwable $failure) {
            return [
                'status' => 'FAIL',
                'detail' => sprintf('scanner drill failed: %s', $failure->getMessage()),
            ];
        } finally {
            @unlink($infectedPath);
            @unlink($cleanPath);
        }
    }

    /**
     * A probe email through the SMTP transport; without SMTP configured
     * (the dev log driver) there is nothing to drill.
     *
     * @return array{status: string, detail: string}
     */
    private function mailDrill(): array
    {
        if (! $this->smtpConfigured) {
            return [
                'status' => 'SKIP',
                'detail' => 'email.SMTPHost is empty (log driver) — the SMTP drill needs the harness Mailpit (or the production relay)',
            ];
        }

        $to = 'harness-probe@fontmarket.invalid';

        try {
            $accepted = $this->mailer->send(
                $to,
                'FontMarket harness mail drill',
                '<p>FontMarket local-integration harness probe. This email verifies the SMTP transport; you should not receive it outside the Mailpit catch-all.</p>',
            );

            return $accepted
                ? ['status' => 'PASS', 'detail' => sprintf('SMTP probe accepted for %s — check the Mailpit inbox for the rendered message', $to)]
                : ['status' => 'FAIL', 'detail' => 'the SMTP transport rejected the probe send'];
        } catch (Throwable $failure) {
            return [
                'status' => 'FAIL',
                'detail' => sprintf('mail drill failed: %s', $failure->getMessage()),
            ];
        }
    }

    /**
     * The EICAR test file bytes, assembled from parts (see scannerDrill's
     * docblock for the source reference and the rationale).
     */
    private function eicarTestBytes(): string
    {
        return implode('', [
            'X5O!%P@AP[4\\PZX54(P^)7CC)7}$EIC',
            'AR-STANDARD-ANTIVIRUS-TEST-',
            'FILE!$H+H*',
        ]);
    }
}
