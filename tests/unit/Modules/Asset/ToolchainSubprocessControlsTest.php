<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Infrastructure\Preview\ToolchainUnavailable;
use Modules\Asset\Infrastructure\Preview\Woff2SubsetToolchain;
use Tests\Support\TestCase;

/**
 * S3-M13-C (re-audit work order §6.3): the WOFF2 subprocess controls —
 * the bounded process runner that replaces the unbounded exec():
 * wall-clock timeout with process termination, bounded + marked
 * captured output, typed non-zero-exit and missing-output failures,
 * the oversized-output refusal, partial-output cleanup on EVERY
 * failure path, path escaping (spaces/specials never inject), and
 * the unconfigured-binary fail-closed lane.
 *
 * The lanes drive REAL fake executables (bash scripts) — the timeout,
 * the capture cap, and the cleanup are observable process facts, not
 * mocked shapes.
 *
 * @covers S3-M13 (the subprocess half)
 */
final class ToolchainSubprocessControlsTest extends TestCase
{
    private string $baseDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->baseDir = sys_get_temp_dir() . '/fontmarket-s3m13c-' . bin2hex(random_bytes(4));
        mkdir($this->baseDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->baseDir);

        parent::tearDown();
    }

    public function testTheTimeoutTerminatesTheProcess(): void
    {
        $hanging = $this->script("#!/bin/bash\nsleep 20\n");

        $started = microtime(true);
        $caught  = null;

        try {
            (new Woff2SubsetToolchain($hanging, 1))->generateWoff2Subset($this->master(), $this->target());
            self::fail('The hanging toolchain must be terminated at the deadline.');
        } catch (\RuntimeException $failure) {
            $caught = $failure;
        }

        self::assertLessThan(10.0, microtime(true) - $started, 'The runner returns at the deadline, never waits for the hang.');
        self::assertStringContainsString('timed out', $caught->getMessage());
    }

    public function testTheCapturedOutputIsBoundedAndMarkedTruncated(): void
    {
        $chatty = $this->script("#!/bin/bash\nfor i in \$(seq 1 400); do echo \"chatty line \$i with padding padding padding\"; done\nexit 7\n");

        try {
            (new Woff2SubsetToolchain($chatty, 10, 256))->generateWoff2Subset($this->master(), $this->target());
            self::fail('The non-zero exit must surface.');
        } catch (\RuntimeException $failure) {
            self::assertStringContainsString('exited 7', $failure->getMessage());
            self::assertStringContainsString('truncated', $failure->getMessage(), 'The capture cap is explicit, never silent.');
            self::assertLessThan(900, strlen($failure->getMessage()), 'The failure message never carries the unbounded rant.');
        }
    }

    public function testTheNonZeroExitIsATypedFailure(): void
    {
        $failing = $this->script("#!/bin/bash\necho boom >&2\nexit 3\n");

        try {
            (new Woff2SubsetToolchain($failing, 10))->generateWoff2Subset($this->master(), $this->target());
            self::fail('The failed exit must surface.');
        } catch (\RuntimeException $failure) {
            self::assertStringContainsString('exited 3', $failure->getMessage());
            self::assertStringContainsString('boom', $failure->getMessage(), 'The captured stderr rides the failure.');
        }
    }

    public function testTheMissingOutputIsATypedFailure(): void
    {
        $silent = $this->script("#!/bin/bash\nexit 0\n");

        try {
            (new Woff2SubsetToolchain($silent, 10))->generateWoff2Subset($this->master(), $this->target());
            self::fail('An exit-0 run without the output file must fail.');
        } catch (\RuntimeException $failure) {
            self::assertStringContainsString('did not produce', $failure->getMessage());
        }
    }

    public function testTheOversizedOutputIsRefusedAndCleaned(): void
    {
        $bloaty = $this->script("#!/bin/bash\nhead -c 6291456 /dev/zero > \"\$2\"\nexit 0\n");

        try {
            (new Woff2SubsetToolchain($bloaty, 20))->generateWoff2Subset($this->master(), $target = $this->target());
            self::fail('The oversized output must be refused.');
        } catch (\RuntimeException $failure) {
            self::assertStringContainsString('ceiling', $failure->getMessage());
        }

        self::assertFileDoesNotExist($target ?? $this->target(), 'The oversized output is cleaned, never left behind.');
    }

    public function testThePartialOutputIsCleanedOnFailure(): void
    {
        $partial = $this->script("#!/bin/bash\nhead -c 1024 /dev/zero > \"\$2\"\nexit 1\n");

        $target = $this->target();

        try {
            (new Woff2SubsetToolchain($partial, 10))->generateWoff2Subset($this->master(), $target);
            self::fail('The failed run must surface.');
        } catch (\RuntimeException $failure) {
            self::assertStringContainsString('exited 1', $failure->getMessage());
        }

        self::assertFileDoesNotExist($target, 'The partial output file is deleted on every failure path.');
    }

    public function testPathsAreEscapedNeverInjected(): void
    {
        $master = $this->baseDir . '/my master;file.ttf';
        $target = $this->baseDir . '/out put.woff2';

        file_put_contents($master, 'the-master-bytes');
        $copier = $this->script("#!/bin/bash\ncp \"\$1\" \"\$2\"\nexit 0\n");

        (new Woff2SubsetToolchain($copier, 10))->generateWoff2Subset($master, $target);

        self::assertSame('the-master-bytes', (string) file_get_contents($target), 'Specials in paths never inject — the bytes round-trip.');
    }

    public function testTheUnconfiguredBinaryStaysFailClosed(): void
    {
        $this->expectException(ToolchainUnavailable::class);

        (new Woff2SubsetToolchain(null, 10))->generateWoff2Subset($this->master(), $this->target());
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private function script(string $body): string
    {
        $path = tempnam($this->baseDir, 'fm-s3m13c-tool-');

        file_put_contents($path, $body . "\n");
        chmod($path, 0755);

        return $path;
    }

    private function master(): string
    {
        $path = $this->baseDir . '/master.otf';
        file_put_contents($path, 'the-master-bytes');

        return $path;
    }

    private function target(): string
    {
        return $this->baseDir . '/target.woff2';
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }
}
