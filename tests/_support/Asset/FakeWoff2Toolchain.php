<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Domain\Contracts\FontToolchainInterface;

/**
 * Configurable WOFF2 toolchain double (S3-M06 lanes): 'valid' writes a
 * REAL minimal WOFF2 (the S3-M05 fixture shape — magic + table directory
 * + the mandatory head entry, so the deep gate accepts it), 'fail'
 * throws (toolchain failure), 'garbage' writes a magic-matched body that
 * the S3-M05 deep gate must reject.
 *
 * @covers S3-M06
 */
final class FakeWoff2Toolchain implements FontToolchainInterface
{
    /** Real minimal WOFF2 — 48-byte header + 16-byte directory ('head'). */
    public const MINIMAL_WOFF2 = "wOF2\x00\x00\x00\x01\x00\x00\x00@\x00\x00\x00\x10\x00\x01\x00\x00\x00\x00\x00P\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00head\x00\x00\x00\x00\x00\x00\x004\x00\x00\x004";

    public function __construct(
        private readonly string $behavior = 'valid',
    ) {
    }

    public function generateWoff2Subset(string $masterLocalPath, string $targetPath): void
    {
        match ($this->behavior) {
            'valid'  => file_put_contents($targetPath, self::MINIMAL_WOFF2),
            'garbage' => file_put_contents($targetPath, "wOF2-garbage-not-a-real-table-directory"),
            'fail'   => throw new \RuntimeException('fake toolchain exploded mid-subset'),
            default  => throw new \InvalidArgumentException('unknown behavior'),
        };
    }
}
