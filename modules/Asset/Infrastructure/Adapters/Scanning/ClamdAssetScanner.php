<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Scanning;

use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Domain\Enums\ScanVerdict;
use Modules\Asset\Domain\ValueObjects\ScanOutcome;
use Modules\Asset\Domain\ValueObjects\ScanSubject;

/**
 * REAL local antivirus scanner over clamd — the ClamAV daemon
 * INSTREAM protocol (ADR-0023; owner decision 2026-12-22: local
 * antivirus scanning with ClamAV).
 *
 * Protocol (clamd(8) INSTREAM): connect to the unix or TCP socket,
 * send "zINSTREAM\0", stream the file as length-prefixed chunks
 * (4-byte big-endian), terminate with a zero-length chunk; clamd
 * answers "stream: OK" or "stream: <signature> FOUND".
 *
 * FAIL-CLOSED policy (owner requirement, enforced here):
 *   - clamd unreachable / connect or read timeout / protocol garbage /
 *     size limit -> ScannerUnavailable is THROWN — the scan is not
 *     completed, so the upload stays quarantined in the scanning stage;
 *     nothing is ever marked passed by default. Scanning is NEVER
 *     silently skipped when the engine is unavailable;
 *   - a READ ERROR on the staged bytes (fread === false — distinct from
 *     the normal EOF empty string) fails closed BEFORE the zero-length
 *     terminator is sent: an incomplete stream can never receive a
 *     clean verdict for bytes that were never scanned (HARN-04); every
 *     wire frame is written COMPLETELY — a short fwrite is retried, a
 *     dead write fails closed;
 *   - "stream: OK" is the ONLY clean verdict (exact match);
 *   - a FOUND verdict -> ScanVerdict::REJECTED with the signature name
 *     (drives scanning -> rejected; the version can never become
 *     ready);
 *   - findings text carries the signature and scanner name only — no
 *     paths with user data are echoed beyond the object key facts
 *     already server-held.
 *
 * Configuration (env; see fromEnvironment):
 *   - asset.clamd.host + asset.clamd.port   (TCP mode, default port 3310)
 *     OR asset.clamd.socket                 (unix socket, default
 *     /var/run/clamav/clamd.ctl)
 *   - asset.clamd.timeoutSeconds (default 30)
 *   Host wins over socket when both are set (explicit TCP posture).
 *
 * MOCK vs REAL evidence note: tests drive this adapter against a
 * scripted local socket server that SPEAKS the clamd INSTREAM
 * protocol — a protocol-level simulation (labeled mock); verification
 * against a real ClamAV deployment (virus definitions, signature
 * freshness, daemon supervision) is owner-side work per
 * docs/audit/EXTERNAL-INTEGRATION-PLAN.md.
 *
 * @covers STR-006 (ADR-0023)
 */
final class ClamdAssetScanner implements AssetScannerInterface
{
    private const INSTREAM_COMMAND = "zINSTREAM\x00";

    /** Streaming chunk size (bytes) — clamd reads length-prefixed chunks. */
    private const CHUNK_SIZE = 32768;

    private const CLEAN_REPLY = 'stream: OK';

    private const DEFAULT_SOCKET = '/var/run/clamav/clamd.ctl';

    private const DEFAULT_PORT = 3310;

    private const DEFAULT_TIMEOUT_SECONDS = 30;

    /** @param int|null $port null forces unix-socket mode */
    public function __construct(
        private readonly string $host = '',
        private readonly ?int $port = null,
        private readonly string $unixSocket = self::DEFAULT_SOCKET,
        private readonly int $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
    }

    /**
     * Environment factory (raw env reads so it works pre-boot too).
     */
    public static function fromEnvironment(): self
    {
        $host = trim((string) ($_ENV['asset.clamd.host'] ?? $_SERVER['asset.clamd.host'] ?? getenv('asset.clamd.host') ?: ''));

        $portRaw = (string) ($_ENV['asset.clamd.port'] ?? $_SERVER['asset.clamd.port'] ?? getenv('asset.clamd.port') ?: '');

        $socket = trim((string) ($_ENV['asset.clamd.socket'] ?? $_SERVER['asset.clamd.socket'] ?? getenv('asset.clamd.socket') ?: ''));

        $timeoutRaw = (string) ($_ENV['asset.clamd.timeoutSeconds'] ?? $_SERVER['asset.clamd.timeoutSeconds'] ?? getenv('asset.clamd.timeoutSeconds') ?: '');

        return new self(
            host: $host,
            port: $host !== '' ? ($portRaw !== '' ? (int) $portRaw : self::DEFAULT_PORT) : null,
            unixSocket: $socket !== '' ? $socket : self::DEFAULT_SOCKET,
            timeoutSeconds: $timeoutRaw !== '' ? max(1, (int) $timeoutRaw) : self::DEFAULT_TIMEOUT_SECONDS,
        );
    }

    public function scan(ScanSubject $subject): ScanOutcome
    {
        $path = $subject->stagingPath;

        if ($path === '' || ! is_file($path)) {
            throw ScannerUnavailable::stagingUnreadable($subject->objectKey);
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw ScannerUnavailable::stagingUnreadable($subject->objectKey);
        }

        $connection = $this->connect();

        try {
            $this->streamFile($connection, $handle);
        } finally {
            fclose($handle);
        }

        $reply = $this->readReply($connection);

        if ($reply === self::CLEAN_REPLY) {
            return new ScanOutcome(
                scanner: 'clamd',
                verdict: ScanVerdict::PASSED,
                findings: 'clamd: stream OK — no signature matched',
            );
        }

        if (str_ends_with($reply, ' FOUND')) {
            $signature = trim(substr($reply, strlen('stream: '), -strlen(' FOUND')));

            return new ScanOutcome(
                scanner: 'clamd',
                verdict: ScanVerdict::REJECTED,
                findings: sprintf('clamd: malware signature "%s" FOUND in quarantined object', $signature),
            );
        }

        // Indeterminate replies (ERROR: size limit exceeded, unknown
        // command, garbage) — the scan did NOT complete: fail closed.
        throw ScannerUnavailable::protocol($reply !== '' ? $reply : 'empty reply from clamd');
    }

    // ----------------------------------------------------------------
    // clamd INSTREAM wire protocol
    // ----------------------------------------------------------------

    /** @return resource connected socket */
    private function connect()
    {
        $target = $this->host !== ''
            ? sprintf('tcp://%s:%d', $this->host, $this->port ?? self::DEFAULT_PORT)
            : sprintf('unix://%s', $this->unixSocket);

        $connection = @stream_socket_client($target, $errno, $errstr, (float) $this->timeoutSeconds);

        if ($connection === false) {
            throw ScannerUnavailable::unreachable(sprintf('clamd %s connect failed (%d: %s)', $this->host !== '' ? 'TCP' : 'unix-socket', $errno, $errstr));
        }

        stream_set_timeout($connection, $this->timeoutSeconds);

        return $connection;
    }

    /**
     * Stream the ENTIRE staged file as length-prefixed chunks.
     *
     * fread's return values are DISCRIMINATED (HARN-04): '' is the
     * normal end-of-file; false is a READ ERROR. The old loop treated
     * both as loop-exit and then sent the zero-length terminator — a
     * partial stream that clamd happened to verdict OK became PASSED.
     * Now a read error fails closed BEFORE the terminator: the
     * complete bytes were never sent, so no clean verdict is possible.
     *
     * Every frame (command, chunk, terminator) is written COMPLETELY:
     * a short fwrite is retried until the frame is fully sent; a false
     * or zero-length write fails closed.
     *
     * @param resource $connection
     * @param resource $fileHandle
     */
    private function streamFile($connection, $fileHandle): void
    {
        $this->writeEntireFrame($connection, self::INSTREAM_COMMAND);

        while (true) {
            $chunk = fread($fileHandle, self::CHUNK_SIZE);

            if ($chunk === false) {
                throw ScannerUnavailable::unreachable('staging file read failed mid-stream — the complete bytes were never sent');
            }

            if ($chunk === '') {
                break; // normal EOF
            }

            $this->writeEntireFrame($connection, pack('N', strlen($chunk)) . $chunk);
        }

        // Zero-length chunk terminates the stream — only reached when
        // the WHOLE file was streamed.
        $this->writeEntireFrame($connection, pack('N', 0));
    }

    /**
     * Write the full frame or fail closed: a short fwrite is a partial
     * send (retry the remainder); a dead write is an unavailable engine.
     *
     * @param resource $connection
     */
    private function writeEntireFrame($connection, string $frame): void
    {
        $sent  = 0;
        $total = strlen($frame);

        while ($sent < $total) {
            $written = @fwrite($connection, substr($frame, $sent));

            if ($written === false || $written === 0) {
                throw ScannerUnavailable::unreachable('failed to stream scan bytes to clamd (partial send)');
            }

            $sent += $written;
        }
    }

    /**
     * Read clamd's verdict line (NUL-terminated).
     *
     * @param resource $connection
     */
    private function readReply($connection): string
    {
        $reply = '';

        while (true) {
            $byte = @fread($connection, 1);

            if ($byte === false || $byte === '') {
                $meta = stream_get_meta_data($connection);

                if (($meta['timed_out'] ?? false) === true) {
                    throw ScannerUnavailable::unreachable(sprintf('clamd read timed out after %d seconds', $this->timeoutSeconds));
                }

                break; // connection closed (with or without a verdict)
            }

            if ($byte === "\x00") {
                break;
            }

            $reply .= $byte;
        }

        return trim($reply);
    }
}
