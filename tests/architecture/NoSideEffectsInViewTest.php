<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Tests\Support\TestCase;

/**
 * Guardrail: views and layouts must be side-effect free (PRD §27.3, PERF-DATA-05).
 *
 * Scans app/Views for forbidden tokens: queries, models, storage SDK calls,
 * network calls. This is the static portion; query-count regression evidence
 * is collected at the owner environment (WAV-01).
 *
 * @covers PRD PERF-DATA-05 STORAGE-RENDER-01 FRONTEND-DATA-01
 */
final class NoSideEffectsInViewTest extends TestCase
{
    private const SCAN_DIR = ROOTPATH . 'app/Views';

    private const FORBIDDEN = [
        'model('       => 'model() call',
        'db->'         => 'database usage',
        'new \Config\Database' => 'database config',
        'service(\'database'   => 'database service',
        'curlRequest'  => 'network call',
        'CURLRequest'  => 'network call',
        'storage()'    => 'storage service call',
        'ObjectStorage' => 'storage SDK',
        'S3Adapter'    => 'storage adapter',
        '->presign'    => 'presign operation',
        'file_get_contents' => 'file IO',
        'file_put_contents' => 'file IO',
        'exec('        => 'process execution',
    ];

    public function testViewsDoNotContainQueriesOrStorageOrNetworkCalls(): void
    {
        $violations = [];
        $files = $this->viewFiles();

        $this->assertNotEmpty($files, 'view files must exist for the guard to scan');

        foreach ($files as $file) {
            $content = (string) file_get_contents($file);

            foreach (self::FORBIDDEN as $needle => $label) {
                if (str_contains($content, $needle)) {
                    $violations[] = sprintf('%s: %s (%s)', $file, $label, $needle);
                }
            }
        }

        $this->assertSame([], $violations, "Forbidden render-path tokens found:\n" . implode("\n", $violations));
    }

    public function testViewsDoNotResolvePermissionsInRowLoops(): void
    {
        $violations = [];

        foreach ($this->viewFiles() as $file) {
            $content = (string) file_get_contents($file);

            // RBAC-REQ-02: no permission lookups inside views
            if (str_contains($content, '->can(') || str_contains($content, 'hasPermission(')) {
                $violations[] = $file;
            }
        }

        $this->assertSame([], $violations, 'Views must receive capability flags, never resolve permissions.');
    }

    /**
     * @return list<string>
     */
    private function viewFiles(): array
    {
        // Stock framework error views (app/Views/errors/**) are verbatim
        // appstarter copies of CI4's Whoops/debug pages — their file IO is
        // the framework's own error rendering, not an authored render path.
        // The guardrail covers AUTHORED views and layouts only.
        $excludedPrefix = self::SCAN_DIR . DIRECTORY_SEPARATOR . 'errors' . DIRECTORY_SEPARATOR;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::SCAN_DIR, \FilesystemIterator::SKIP_DOTS)
        );

        $files = [];

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php'
                && ! str_starts_with($file->getPathname(), $excludedPrefix)) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }
}
