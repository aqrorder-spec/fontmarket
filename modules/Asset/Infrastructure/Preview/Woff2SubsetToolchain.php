<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Preview;

use Modules\Asset\Domain\Contracts\FontToolchainInterface;

/**
 * The default WOFF2 subset toolchain seam (S3-M06 / AST-S3-09).
 *
 * The pinned tool is an OWNER decision ("select/pin maintained font
 * toolchain and license", work order §5 S3-M06): the binary path is
 * constructor-injected (production: from deploy config / env —
 * AssetRules::PREVIEW_TOOLCHAIN_BINARY documents the seam; null in
 * every default posture, including CI, where NO font toolchain
 * exists). Unconfigured -> ToolchainUnavailable — the pipeline records
 * preview-unavailable and the master stays safe.
 *
 * When pinned, the invocation is strictly argument-escaped
 * (escapeshellarg on BOTH paths — never user input in the command
 * line), the output path is a caller-owned temp file, and the OUTPUT
 * is deep-validated by the caller (the S3-M05 gate) before anything
 * is stored: a toolchain producing garbage fails closed.
 *
 * @covers S3-M06
 */
final class Woff2SubsetToolchain implements FontToolchainInterface
{
    public function __construct(
        private readonly ?string $binary = null,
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
            '%s %s %s 2>&1',
            escapeshellarg($this->binary),
            escapeshellarg($masterLocalPath),
            escapeshellarg($targetPath),
        );

        $output   = [];
        $exitCode = 0;

        exec($command, $output, $exitCode);

        if ($exitCode !== 0) {
            throw new \RuntimeException(sprintf(
                'the WOFF2 toolchain exited %d: %s',
                $exitCode,
                mb_substr(implode("\n", $output), 0, 200),
            ));
        }
    }
}
