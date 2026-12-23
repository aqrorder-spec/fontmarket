#!/usr/bin/env php
<?php

declare(strict_types=1);

/** Compare canonical MySQL/MariaDB schema snapshots and fail on drift. */

function fail(string $message): never
{
    fwrite(STDERR, "SCHEMA PARITY FAILED: {$message}\n");
    exit(1);
}

if ($argc !== 3) {
    fail('Usage: php compare-schema-contracts.php <mysql-snapshot.json> <mariadb-snapshot.json>');
}

$load = static function (string $path): array {
    $contents = @file_get_contents($path);
    if ($contents === false) {
        fail('Snapshot not found: ' . $path);
    }
    $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($decoded['tables'] ?? null) || ! isset($decoded['contract_version']) || ! isset($decoded['server_version'])) {
        fail('Invalid or incomplete snapshot format: ' . $path);
    }

    return $decoded;
};

$left = $load($argv[1]);
$right = $load($argv[2]);

$differences = [];
$walk = static function (mixed $a, mixed $b, string $path) use (&$walk, &$differences): void {
    if (gettype($a) !== gettype($b)) {
        $differences[] = sprintf('%s: type differs (%s vs %s)', $path, gettype($a), gettype($b));
        return;
    }

    if (! is_array($a)) {
        if ($a !== $b) {
            $differences[] = sprintf('%s: %s != %s', $path, var_export($a, true), var_export($b, true));
        }
        return;
    }

    $keys = array_unique(array_merge(array_keys($a), array_keys($b)));
    sort($keys, SORT_STRING);
    foreach ($keys as $key) {
        $childPath = $path === '' ? (string) $key : $path . '.' . $key;
        if (! array_key_exists($key, $a)) {
            $differences[] = $childPath . ': absent from MySQL snapshot';
            continue;
        }
        if (! array_key_exists($key, $b)) {
            $differences[] = $childPath . ': absent from MariaDB snapshot';
            continue;
        }
        $walk($a[$key], $b[$key], $childPath);
    }
};

$walk($left['tables'], $right['tables'], 'tables');

if ($differences !== []) {
    foreach (array_slice($differences, 0, 200) as $difference) {
        fwrite(STDERR, ' - ' . $difference . "\n");
    }
    if (count($differences) > 200) {
        fwrite(STDERR, sprintf(" ... %d additional difference(s) omitted\n", count($differences) - 200));
    }
    fail(sprintf('%d schema difference(s) between MySQL %s and MariaDB %s.', count($differences), $left['server_version'] ?? 'unknown', $right['server_version'] ?? 'unknown'));
}

printf(
    "SCHEMA PARITY PASSED: %d tables; MySQL %s and MariaDB %s have identical canonical columns, indexes, FK actions and CHECK constraints (fingerprint %s).\n",
    count($left['tables']),
    $left['server_version'] ?? 'unknown',
    $right['server_version'] ?? 'unknown',
    $left['sha256'] ?? 'not available',
);
