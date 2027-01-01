#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Portable static regression fixtures for the schema contract tools.
 * Run from any directory: php tests/run-schema-contract-fixtures.php
 */

function abortTest(string $message): never
{
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
}

function assertTrue(bool $condition, string $message): void
{
    if (! $condition) {
        abortTest($message);
    }
}

function runProcess(array $command, ?string $cwd = null): array
{
    $process = proc_open(
        $command,
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $cwd,
    );
    if (! is_resource($process)) {
        abortTest('Unable to start: ' . implode(' ', $command));
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);

    return [$status, (string) $stdout, (string) $stderr];
}

function removeTree(string $directory): void
{
    if (! is_dir($directory)) {
        return;
    }
    $items = scandir($directory);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && ! is_link($path)) {
            removeTree($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($directory);
}

$packageRoot = dirname(__DIR__);
$exporter = $packageRoot . '/scripts/database/schema-contract.php';
$comparator = $packageRoot . '/scripts/database/compare-schema-contracts.php';
$manifestPath = $packageRoot . '/scripts/database/schema-contract.json';

foreach ([$exporter, $comparator, $manifestPath] as $path) {
    assertTrue(is_file($path), 'Required package file missing: ' . $path);
}

foreach ([$exporter, $comparator] as $phpFile) {
    [$status, $stdout, $stderr] = runProcess([PHP_BINARY, '-l', $phpFile]);
    assertTrue($status === 0, 'PHP syntax check failed: ' . $stderr . $stdout);
}

$manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
// PM-RIDER-03 (2027-01-02): the manifest pins resynced to the contract's
// REAL first-hand values (they had been left stale at PM5-REM-02's counts
// through the Analytics-Id, S3, MOM-02 and PM-RIDER-03 schema batches —
// the fixtures runner is not wired into any workflow, so the staleness
// stayed dormant; a ledger-hygiene note rides the batch's closure docs).
assertTrue(count($manifest['migration_files'] ?? []) === 46, 'Expected exactly 46 migration files (45 + the D06-BUILD-01 localization fx_rate_snapshots table).');
assertTrue(count($manifest['migration_blob_sha1'] ?? []) === 46, 'Expected 46 migration fingerprints.');
assertTrue(count($manifest['expected_tables'] ?? []) === 80, 'Expected exactly 80 production tables (79 + fx_rate_snapshots).');
assertTrue(count($manifest['required_columns'] ?? []) === 69, 'Expected 69 module-owned tables.');
assertTrue(array_sum(array_map('count', $manifest['required_columns'])) === 684, 'Expected exactly 684 manifest columns (675 + fx_rate_snapshots 9 — module_column_count equals the sum).');
assertTrue(count($manifest['required_primary_keys'] ?? []) === 69, 'Expected 69 primary-key assertions.');
assertTrue(count($manifest['required_unique_indexes'] ?? []) === 69, 'Expected 69 unique-index assertions (68 + the D06-BUILD-01 fx_rate_snapshots natural key).');
assertTrue(count($manifest['required_indexes'] ?? []) === 59, 'Expected 59 query-index assertions (58 + the fx_rate_snapshots pair-lookup key).');
assertTrue(count($manifest['required_foreign_keys'] ?? []) === 102, 'Expected 102 foreign-key assertions (101 + fx_rate_snapshots.recorded_by -> users).');
assertTrue(array_keys($manifest['migration_blob_sha1']) !== [], 'Migration fingerprint map is empty.');
assertTrue(
    array_diff($manifest['migration_files'], array_keys($manifest['migration_blob_sha1'])) === [],
    'At least one migration file has no fingerprint.',
);

$tempRoot = sys_get_temp_dir() . '/fontmarket-schema-contract-' . bin2hex(random_bytes(6));
$fixtureScriptDir = $tempRoot . '/scripts/database';
$fixtureMigration = $tempRoot . '/modules/Fixture/Database/Migrations/2026-01-01-000001_CreateFixture.php';
if (! mkdir($fixtureScriptDir, 0775, true) && ! is_dir($fixtureScriptDir)) {
    abortTest('Unable to create temporary script directory.');
}
if (! mkdir(dirname($fixtureMigration), 0775, true) && ! is_dir(dirname($fixtureMigration))) {
    abortTest('Unable to create temporary migration directory.');
}

try {
    copy($exporter, $fixtureScriptDir . '/schema-contract.php');
    $migrationSource = "<?php\n// fixture migration\n";
    file_put_contents($fixtureMigration, $migrationSource);
    $gitBlobSha = sha1('blob ' . strlen($migrationSource) . "\0" . $migrationSource);
    $relativeMigration = 'modules/Fixture/Database/Migrations/2026-01-01-000001_CreateFixture.php';

    $fixtureContract = [
        'contract_version' => 3,
        'source_commit' => 'fixture',
        'module_migration_file_count' => 1,
        'module_owned_table_count' => 1,
        'module_column_count' => 1,
        'migration_files' => [$relativeMigration],
        'migration_blob_sha1' => [$relativeMigration => $gitBlobSha],
        'required_columns' => ['fixture_table' => ['id']],
        'required_primary_keys' => [['table' => 'fixture_table', 'columns' => ['id']]],
        'required_unique_indexes' => [],
        'required_indexes' => [],
        'required_foreign_keys' => [],
    ];
    $fixtureContractPath = $fixtureScriptDir . '/fixture-contract.json';
    file_put_contents($fixtureContractPath, json_encode($fixtureContract, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    [$status, $stdout, $stderr] = runProcess([
        PHP_BINARY,
        $fixtureScriptDir . '/schema-contract.php',
        '--contract',
        $fixtureContractPath,
        '--output',
        $tempRoot . '/ignored-separated.json',
        '--check-only',
    ], $tempRoot);
    assertTrue($status === 0, 'Valid migration fingerprint should pass with separated CLI options: ' . $stderr . $stdout);
    assertTrue(str_contains($stdout, 'MIGRATION CONTRACT PASSED'), 'Static fixture success message missing.');

    [$status, $stdout, $stderr] = runProcess([
        PHP_BINARY,
        $fixtureScriptDir . '/schema-contract.php',
        '--contract=' . $fixtureContractPath,
        '--output=' . $tempRoot . '/ignored-equals.json',
        '--check-only',
    ], $tempRoot);
    assertTrue($status === 0, 'Valid migration fingerprint should pass with equals CLI options: ' . $stderr . $stdout);

    file_put_contents($fixtureMigration, $migrationSource . "// changed after review\n");
    [$status, $stdout, $stderr] = runProcess([
        PHP_BINARY,
        $fixtureScriptDir . '/schema-contract.php',
        '--contract=' . $fixtureContractPath,
        '--check-only',
    ], $tempRoot);
    assertTrue($status !== 0, 'Modified migration must fail the fingerprint gate.');
    assertTrue(str_contains(strtolower($stderr), 'source changed'), 'Fingerprint mismatch diagnostic missing.');

    copy($comparator, $fixtureScriptDir . '/compare-schema-contracts.php');
    $mysqlSnapshot = [
        'contract_version' => 3,
        'server_version' => '8.4-fixture',
        'sha256' => 'fixture-sha',
        'tables' => ['fixture_table' => ['columns' => [['name' => 'id', 'column_type' => 'bigint unsigned']]]],
    ];
    $mariaSnapshot = $mysqlSnapshot;
    $mariaSnapshot['server_version'] = '11.4-fixture';
    $mysqlPath = $tempRoot . '/mysql.json';
    $mariaPath = $tempRoot . '/mariadb.json';
    file_put_contents($mysqlPath, json_encode($mysqlSnapshot, JSON_THROW_ON_ERROR));
    file_put_contents($mariaPath, json_encode($mariaSnapshot, JSON_THROW_ON_ERROR));

    [$status, $stdout, $stderr] = runProcess([
        PHP_BINARY,
        $fixtureScriptDir . '/compare-schema-contracts.php',
        $mysqlPath,
        $mariaPath,
    ]);
    assertTrue($status === 0, 'Equivalent snapshots should pass parity: ' . $stderr . $stdout);

    $mariaSnapshot['tables']['fixture_table']['columns'][0]['column_type'] = 'int unsigned';
    file_put_contents($mariaPath, json_encode($mariaSnapshot, JSON_THROW_ON_ERROR));
    [$status, $stdout, $stderr] = runProcess([
        PHP_BINARY,
        $fixtureScriptDir . '/compare-schema-contracts.php',
        $mysqlPath,
        $mariaPath,
    ]);
    assertTrue($status !== 0, 'Different column types must fail parity.');
    assertTrue(str_contains(strtolower($stderr), 'schema difference'), 'Parity mismatch diagnostic missing.');

    // ------------------------------------------------------------------
    // MariaDB metadata normalizers (batch-1 CI finding on the MariaDB
    // lane: "expected NULL, got 'NULL'" / "expected 'draft', got
    // '\'draft\''"): normalizeDefault must canonicalize MariaDB's
    // representations to MySQL's, without touching MySQL-side values.
    // The REAL function text is extracted from the exporter and evaled
    // here so the fixture always tests the shipped implementation.
    // ------------------------------------------------------------------
    $exporterSource = (string) file_get_contents($exporter);
    assertTrue(preg_match('/^function normalizeDefault\(.*?\n\}/ms', $exporterSource, $fnMatch) === 1, 'normalizeDefault function not found in exporter.');
    eval($fnMatch[0]);

    assertTrue(normalizeDefault(null) === null, 'MySQL no-default (NULL) must stay null.');
    assertTrue(normalizeDefault('draft') === 'draft', 'MySQL unquoted string default must pass through.');
    assertTrue(normalizeDefault('0') === '0', 'Numeric default must pass through unquoted on both engines.');
    assertTrue(normalizeDefault('NULL') === null, 'MariaDB no-default literal string NULL must normalize to null.');
    assertTrue(normalizeDefault("'draft'") === 'draft', 'MariaDB quoted string default must lose its wrapper.');
    assertTrue(normalizeDefault("'pending_payment'") === 'pending_payment', 'MariaDB quoted status default must lose its wrapper.');
    assertTrue(normalizeDefault("'it''s quoted'") === "it's quoted", 'MariaDB doubled single quotes must unescape.');
    assertTrue(normalizeDefault('current_timestamp') === 'current_timestamp', 'current_timestamp default must stay canonical.');
    assertTrue(normalizeDefault('CURRENT_TIMESTAMP(6)') === 'current_timestamp', 'parameterized current_timestamp default must stay canonical.');

    // MySQL 8.4 reports declared RESTRICT FK actions as 'NO ACTION';
    // MariaDB reports 'RESTRICT' — the exporter normalizes to the
    // declared intent so parity sees one vocabulary.
    assertTrue(preg_match('/^function normalizeFkAction\(.*?\n\}/ms', $exporterSource, $fkMatch) === 1, 'normalizeFkAction function not found in exporter.');
    eval($fkMatch[0]);

    assertTrue(normalizeFkAction('NO ACTION') === 'RESTRICT', "MySQL's NO ACTION must normalize to the declared RESTRICT intent.");
    assertTrue(normalizeFkAction('no action') === 'RESTRICT', 'The normalization is case-insensitive.');
    assertTrue(normalizeFkAction('RESTRICT') === 'RESTRICT', 'RESTRICT passes through unchanged.');
    assertTrue(normalizeFkAction('CASCADE') === 'CASCADE', 'CASCADE passes through unchanged (a REAL semantic difference must stay visible).');
    assertTrue(normalizeFkAction('SET NULL') === 'SET NULL', 'SET NULL passes through unchanged.');
    assertTrue(normalizeFkAction('') === 'RESTRICT', 'An empty action string defaults to RESTRICT.');
    assertTrue(normalizeFkAction(null) === 'RESTRICT', 'A null action defaults to RESTRICT.');

    // ------------------------------------------------------------------
    // PM5-REM-02 (the open-application anchor's parity finding): MySQL
    // 8.4 reports a generated column's expression with charset
    // introducers and parentheses, MariaDB 11.4 the bare expression —
    // normalizeGenerationExpression must canonicalize BOTH to one token
    // stream while keeping a real semantic difference visible.
    // ------------------------------------------------------------------
    assertTrue(preg_match('/^function normalizeGenerationExpression\(.*?\n\}/ms', $exporterSource, $genMatch) === 1, 'normalizeGenerationExpression function not found in exporter.');
    eval($genMatch[0]);

    $mysql8GeneratedColumn = "(case when (`status` in (_utf8mb4\'submitted\',_utf8mb4\'under_review\')) then `user_id` end)";
    $mariaDb11GeneratedColumn = "case when `status` in ('submitted','under_review') then `user_id` end";

    $canonicalMySql   = normalizeGenerationExpression($mysql8GeneratedColumn);
    $canonicalMariaDb = normalizeGenerationExpression($mariaDb11GeneratedColumn);

    assertTrue($canonicalMySql === $canonicalMariaDb, 'MySQL 8.4 and MariaDB 11.4 representations of the SAME generated expression must normalize identically (observed drift: introducers + parentheses + backslash-escaped quotes).');;
    assertTrue($canonicalMySql === "casewhenstatusin'submitted','under_review'thenuser_idend", 'The canonical form is the introducer/backtick/parenthesis/whitespace-free token stream.');
    assertTrue(normalizeGenerationExpression('') === '', 'An empty expression (non-generated column) stays empty.');
    assertTrue(
        normalizeGenerationExpression("case when `status` in ('rejected') then `user_id` end") !== $canonicalMySql,
        'A REAL semantic difference (a different IN list) must stay visible after normalization.',
    );

    fwrite(STDOUT, "PASS: PHP lint, manifest counts, separated/equal CLI option forms, migration fingerprint drift, comparator positive/negative fixtures, and the MariaDB default-value + generated-expression normalizers.\n");
} finally {
    removeTree($tempRoot);
}
