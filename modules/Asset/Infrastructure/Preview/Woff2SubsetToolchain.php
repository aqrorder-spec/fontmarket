<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Preview;

use Modules\Asset\Config\AssetRules;
use Modules\Asset\Domain\Contracts\FontToolchainInterface;

/**
 * The default WOFF2 subset toolchain seam (S3-M06 / AST-S3-09; the
 * S3-M13-C bounded process runner).
 *
 * The pinned tool is an OWNER decision ("select/pin maintained font
 * toolchain and license", work order §5 S3-M06): the binary path is
 * constructor-injected (production: from deploy config / env —
 * AssetRules::PREVIEW_TOOLCHAIN_BINARY documents the seam; null in
 * every default posture, including CI, where NO font toolchain
 * exists). Unconfigured -> ToolchainUnavailable — the pipeline records
 * preview-unavailable and the master stays safe.
 *
 * S3-M13-C — the bounded process runner that REPLACES the unbounded
 * exec(): every invocation is a proc_open with
 *   - STRICT argument escaping (escapeshellarg on ALL THREE operands —
 *     never user input in the command line);
 *   - an ISOLATED working directory (the system temp dir, never the
 *     repo cwd);
 *   - a WALL-CLOCK deadline loop (stream_select + 200ms ticks): over
 *     the deadline -> proc_terminate (SIGKILL) + close + the
 *     partial-output cleanup + the typed timeout failure — a hung
 *     toolchain can never hang the worker;
 *   - BOUNDED captured output (stdout + stderr capped; the failure
 *     message carries the truncation marker, never the rant);
 *   - the post-run gates: non-zero exit, exit-0-without-output, and
 *     the OUTPUT-SIZE pre-check (MAX_PREVIEW_BYTES — defense in depth
 *     ahead of the caller's own deep gate);
 *   - partial-output cleanup on EVERY failure path.
 *
 * @covers S3-M06 S3-M13
 */
final class Woff2SubsetToolchain implements FontToolchainInterface
{
    private const SELECT_TIMEOUT_MICROSECONDS = 200000;

    public function __construct(
        private readonly ?string $binary = null,
        private readonly int $timeoutSeconds = AssetRules::PREVIEW_TOOLCHAIN_TIMEOUT_SECONDS,
        private readonly int $maxCapturedBytes = AssetRules::PREVIEW_TOOLCHAIN_MAX_CAPTURED_OUTPUT_BYTES,
    ) {
    }

    public function generateWoff2Subset(string $masterLocalPath, string $targetPath): void
    {
        if ($this->binary === null || $this->binary === '') {
            throw ToolchainUnavailable::notConfigured();
        }

        if (! is_executable($this->binary)) {
            throw ToolchainUnavailable::binaryMissing($this->binary);
        }

        $command = sprintf(
            '%s %s %s',
            escapeshellarg($this->binary),
            escapeshellarg($masterLocalPath),
            escapeshellarg($targetPath),
        );

        [$exitCode, $captured] = $this->runBounded($command, $targetPath);

        if ($exitCode !== 0) {
            $this->cleanPartialOutput($targetPath);

            throw $this->toolchainFailure(sprintf(
                'the WOFF2 toolchain exited %d: %s',
                $exitCode,
                $this->bounded($captured),
            ));
        }

        if (! is_file($targetPath) || (int) @filesize($targetPath) === 0) {
            $this->cleanPartialOutput($targetPath);

            throw $this->toolchainFailure('the WOFF2 toolchain did not produce an output file');
        }

        if ((int) @filesize($targetPath) > AssetRules::MAX_PREVIEW_BYTES) {
            $this->cleanPartialOutput($targetPath);

            throw $this->toolchainFailure(sprintf(
                'the WOFF2 toolchain output exceeds the preview size ceiling (%d bytes)',
                AssetRules::MAX_PREVIEW_BYTES,
            ));
        }
    }

    // ----------------------------------------------------------------
    // The bounded process runner
    // ----------------------------------------------------------------

    /**
     * Run the command under the wall-clock deadline with bounded
     * capture. Returns [exitCode, capturedOutput]; throws the typed
     * timeout failure (with the partial-output cleanup) when the
     * deadline elapses.
     *
     * @return array{0: int, 1: string}
     */
    private function runBounded(string $command, string $targetPath): array
    {
        $descriptors = [
            0 => ['pipe', 'r'], // stdin — closed immediately (never fed)
            1 => ['pipe', 'w'], // stdout
            2 => ['pipe', 'w'], // stderr
        ];

        $process = proc_open($command, $descriptors, $pipes, sys_get_temp_dir());

        if (! is_resource($process)) {
            throw $this->toolchainFailure('the WOFF2 toolchain process could not be started');
        }

        fclose($pipes[0]);

        $captured = '';
        $deadline = microtime(true) + max(1, $this->timeoutSeconds);
        $exitCode = null;

        try {
            while (true) {
                $read   = [$pipes[1], $pipes[2]];
                $write  = null;
                $except = null;

                $ready = stream_select($read, $write, $except, 0, self::SELECT_TIMEOUT_MICROSECONDS);

                if ($ready !== false && $ready > 0) {
                    foreach ($read as $pipe) {
                        $chunk = fread($pipe, 8192);

                        if ($chunk !== false && $chunk !== '') {
                            // BOUNDED capture: keep draining the pipe (a
                            // full pipe would stall the child) but keep
                            // only the first cap bytes.
                            if (strlen($captured) < $this->maxCapturedBytes) {
                                $captured .= substr($chunk, 0, $this->maxCapturedBytes - strlen($captured));
                            }
                        }
                    }
                }

                $status = proc_get_status($process);

                if (! $status['running']) {
                    $exitCode = (int) $status['exitcode'];
                    break;
                }

                if (microtime(true) > $deadline) {
                    // SIGKILL the hung toolchain; the finally's proc_close
                    // reaps the corpse (SIGKILL terminates immediately —
                    // the close never hangs on the corpse).
                    proc_terminate($process, 9);
                    $this->cleanPartialOutput($targetPath);

                    throw $this->toolchainFailure(sprintf(
                        'the WOFF2 toolchain timed out after %d seconds and was terminated',
                        max(1, $this->timeoutSeconds),
                    ));
                }
            }

            // Drain any residue still buffered after the exit.
            foreach ([$pipes[1], $pipes[2]] as $pipe) {
                while (($chunk = fread($pipe, 8192)) !== false && $chunk !== '') {
                    if (strlen($captured) < $this->maxCapturedBytes) {
                        $captured .= substr($chunk, 0, $this->maxCapturedBytes - strlen($captured));
                    }
                }
            }
        } finally {
            if (is_resource($process)) {
                proc_close($process);
            }
        }

        return [$exitCode ?? -1, $captured];
    }

    /** The partial-output cleanup: a failed run never leaves a partial artifact. */
    private function cleanPartialOutput(string $targetPath): void
    {
        if (is_file($targetPath)) {
            @unlink($targetPath);
        }
    }

    /**
     * The bounded failure message: the capture rides it with the
     * explicit truncation marker when the cap cut it.
     */
    private function bounded(string $captured): string
    {
        $captured = trim($captured);

        if ($captured === '') {
            return '(no output captured)';
        }

        if (strlen($captured) >= $this->maxCapturedBytes) {
            return substr($captured, 0, $this->maxCapturedBytes) . ' …(truncated at ' . $this->maxCapturedBytes . ' bytes)';
        }

        return mb_substr($captured, 0, 200);
    }

    /** The toolchain failure NEVER touches the master — only the target artifact is cleaned. */
    private function toolchainFailure(string $message): \RuntimeException
    {
        return new \RuntimeException($message);
    }
}
