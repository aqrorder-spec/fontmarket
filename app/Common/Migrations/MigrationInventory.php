<?php

declare(strict_types=1);

namespace Common\Migrations;

/**
 * ERN-3 migration inventory collector + validator (PRD §29.3).
 *
 * Discovery mirrors `MigrationRunner::findMigrations()` for `--all`
 * EXACTLY (same autoloader namespace set, same locator path), and the
 * FQCN of every file is resolved with the SAME locator call the runner
 * uses (FileLocator::getClassname()), so the validator sees every file
 * the runner can see — including files the runner would silently SKIP
 * on an invalid filename (the failure mode this validator exists to
 * catch).
 *
 * Validation rules (PRD §29.3):
 *   1. filename matches the locked runner regex (six-digit HHMMSS; the
 *      four-digit HHMM form is invalid by construction);
 *   2. the FQCN declared in the file (namespace + class) equals the
 *      PSR-4 class the locator resolves from the file path — namespace,
 *      class and filename are one consistent PSR-4 unit;
 *   3. the declared class basename equals the CI4 studly-case name
 *      segment of the filename;
 *   4. the file declares a Migration subclass;
 *   5. no duplicate version prefix across ALL discoverable namespaces;
 *   6. no duplicate class (FQCN).
 *
 * The regex is the framework's own (MigrationRunner::$regex), kept
 * verbatim here as the policy baseline — PRD §29.3 note: the regex is
 * verified against the locked MigrationRunner source, not assumed.
 */
final class MigrationInventory
{
    /** @var string MigrationRunner::$regex, verbatim from the locked CI4 source. */
    public const RUNNER_FILENAME_REGEX = '/\A(\d{4}[_-]?\d{2}[_-]?\d{2}[-_]?\d{6})_(\w+)\z/';

    /**
     * Test-lane namespace (stock framework fixture migration lives
     * there; the runner skips it outside the testing environment).
     */
    private const TESTS_NAMESPACE = 'Tests\Support';

    /**
     * Discoverable namespaces, sorted. Mirrors the runner's `--all` set
     * (all registered PSR-4 namespaces, vendor composer namespaces
     * included) minus the test lane.
     *
     * @return list<string>
     */
    public static function namespaces(): array
    {
        $namespaces = array_keys(service('autoloader')->getNamespace());
        $namespaces = array_values(array_filter(
            $namespaces,
            static fn (string $ns): bool => $ns !== self::TESTS_NAMESPACE,
        ));
        sort($namespaces);

        return $namespaces;
    }

    /**
     * Raw migration file paths for one namespace (locator path identical
     * to MigrationRunner::findNamespaceMigrations()).
     *
     * @return list<string>
     */
    public static function files(string $namespace): array
    {
        return service('locator', true)->listNamespaceFiles($namespace, '/Database/Migrations/');
    }

    /**
     * One entry per discoverable migration file.
     *
     * @return list<array{file: string, namespace: string, version: string, class: string, fqcn: string}>
     */
    public static function entries(): array
    {
        $entries = [];

        foreach (self::namespaces() as $namespace) {
            foreach (self::files($namespace) as $file) {
                if (! str_ends_with($file, '.php')) {
                    continue;
                }

                $filename = basename($file, '.php');

                if (preg_match(self::RUNNER_FILENAME_REGEX, $filename, $m) !== 1) {
                    // Invalid filenames still count as entries — validators
                    // must SEE them (the runner would silently skip them).
                    $entries[] = [
                        'file'      => $file,
                        'namespace' => $namespace,
                        'version'   => '',
                        'class'     => '',
                        'fqcn'      => '',
                    ];

                    continue;
                }

                $entries[] = [
                    'file'      => $file,
                    'namespace' => $namespace,
                    'version'   => $m[1],
                    'class'     => self::expectedClassFor($m[2]),
                    'fqcn'      => (string) service('locator', true)->getClassname($file),
                ];
            }
        }

        return $entries;
    }

    /**
     * Violation strings; empty list = inventory valid.
     *
     * @return list<string>
     */
    public static function validate(): array
    {
        $violations = [];
        $versions   = [];
        $classes    = [];

        foreach (self::entries() as $entry) {
            $filename = basename($entry['file']);

            if ($entry['version'] === '') {
                $violations[] = sprintf(
                    '%s: filename "%s" does not match the runner pattern (six-digit HHMMSS required, PRD §29.1); '
                    . 'MigrationRunner silently skips this file during migrate --all',
                    $entry['file'],
                    $filename,
                );

                continue;
            }

            if (isset($versions[$entry['version']])) {
                $violations[] = sprintf(
                    '%s: duplicate version prefix %s (also %s) — version prefixes must be unique across ALL namespaces (PRD §29.1 rule 7)',
                    $entry['file'],
                    $entry['version'],
                    $versions[$entry['version']],
                );
            } else {
                $versions[$entry['version']] = $entry['file'];
            }

            if ($entry['fqcn'] === '') {
                $violations[] = sprintf(
                    '%s: the locator cannot map this file path to a PSR-4 namespace (registration inconsistency)',
                    $entry['file'],
                );

                continue;
            }

            $declared = self::declaredNamespaceAndClass($entry['file']);

            if ($declared === null) {
                $violations[] = sprintf(
                    '%s: no namespace/class declaration found in the file (must declare a Migration subclass)',
                    $entry['file'],
                );

                continue;
            }

            [$declaredNamespace, $declaredClass] = $declared;

            if ($declaredNamespace . '\\' . $declaredClass !== $entry['fqcn']) {
                $violations[] = sprintf(
                    '%s: FQCN mismatch — file declares "%s" but the PSR-4 path resolves to "%s" (namespace/class/filename consistency)',
                    $entry['file'],
                    $declaredNamespace . '\\' . $declaredClass,
                    $entry['fqcn'],
                );
            }

            if ($declaredClass !== $entry['class']) {
                $violations[] = sprintf(
                    '%s: class name mismatch — file declares class %s but the filename name segment maps to %s (CI4 migration naming convention)',
                    $entry['file'],
                    $declaredClass,
                    $entry['class'],
                );
            }

            if (! self::extendsMigration($entry['file'])) {
                $violations[] = sprintf(
                    '%s: declared class does not extend CodeIgniter\Database\Migration',
                    $entry['file'],
                );
            }

            if (isset($classes[$entry['fqcn']])) {
                $violations[] = sprintf(
                    '%s: duplicate migration class %s (also %s)',
                    $entry['file'],
                    $entry['fqcn'],
                    $classes[$entry['fqcn']],
                );
            } else {
                $classes[$entry['fqcn']] = $entry['file'];
            }
        }

        return $violations;
    }

    /**
     * Expected migration class name for a filename name segment
     * (CI4 make:migration convention: `_`-separated words studly-cased).
     */
    private static function expectedClassFor(string $name): string
    {
        return implode('', array_map('ucfirst', explode('_', $name)));
    }

    /**
     * @return array{string, string}|null [namespace, class]
     */
    private static function declaredNamespaceAndClass(string $file): ?array
    {
        $source = @file_get_contents($file);

        if ($source === false || $source === '') {
            return null;
        }

        if (preg_match('/^namespace\s+([A-Za-z0-9_\\\\]+);/m', $source, $ns) !== 1) {
            return null;
        }

        $classPattern = '(?:final\s+|abstract\s+)?class\s+([A-Za-z0-9_]+)\s+extends\s+Migration\b';

        if (preg_match('/(?:^|\W)' . $classPattern . '/', $source, $class) === 1) {
            return [$ns[1], $class[1]];
        }

        // Fall back to the first class token; the extends check is a
        // separate rule, so a class without "extends Migration" still
        // reports precisely instead of as a parse failure.
        if (preg_match('/(?:^|\W)(?:final\s+|abstract\s+)?class\s+([A-Za-z0-9_]+)/', $source, $fallback) !== 1) {
            return null;
        }

        return [$ns[1], $fallback[1]];
    }

    private static function extendsMigration(string $file): bool
    {
        $source = @file_get_contents($file);

        if ($source === false) {
            return false;
        }

        return preg_match(
            '/(?:^|\W)(?:final\s+|abstract\s+)?class\s+[A-Za-z0-9_]+\s+extends\s+Migration\b/',
            $source,
        ) === 1;
    }
}
