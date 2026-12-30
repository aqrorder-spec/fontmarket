#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * FontMarket database schema contract exporter and verifier.
 *
 * Runs against an already migrated MySQL/MariaDB schema. It checks the
 * migration-owned table manifest, repository-critical columns, required
 * unique indexes and foreign keys, then writes a canonical full-schema
 * snapshot for cross-engine comparison.
 */

const DEFAULT_CONTRACT = __DIR__ . '/schema-contract.json';

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, "SCHEMA CONTRACT FAILED: {$message}\n");
    exit($code);
}

function optionValue(array $argv, string $name, ?string $default = null): ?string
{
    for ($index = 1, $count = count($argv); $index < $count; $index++) {
        $argument = (string) $argv[$index];
        if (str_starts_with($argument, $name . '=')) {
            return substr($argument, strlen($name) + 1);
        }
        if ($argument === $name) {
            $value = $argv[$index + 1] ?? null;
            if ($value === null || str_starts_with((string) $value, '--')) {
                fail(sprintf('Option %s requires a value.', $name));
            }
            return (string) $value;
        }
    }

    return $default;
}

function hasFlag(array $argv, string $flag): bool
{
    return in_array($flag, $argv, true);
}

function gitBlobSha1(string $contents): string
{
    return sha1('blob ' . strlen($contents) . "\0" . $contents);
}

function normalizeDefault(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }

    $value = trim((string) $value);
    if (preg_match('/^current_timestamp(?:\(\d+\))?$/i', $value) === 1) {
        return 'current_timestamp';
    }

    // MariaDB-only metadata representations (narrowly-scoped normalizers,
    // each with a fixture test in tests/run-schema-contract-fixtures.php):
    //
    // 1. MariaDB reports "no default" as the literal string 'NULL' (MySQL
    //    reports NULL). Both engines report a REAL string default of 'NULL'
    //    differently enough that the ambiguity is pre-existing; this
    //    normalizer makes MariaDB match MySQL's representation without
    //    changing any storage or query semantics.
    //
    // 2. MariaDB returns string defaults WITH surrounding single quotes
    //    ('draft' => "'draft'") and doubled-quote escaping; MySQL omits the
    //    quotes. Strip the wrapper so both engines agree.
    if ($value === 'NULL') {
        return null;
    }

    if (preg_match('/^\'(.*)\'$/s', $value, $matches) === 1) {
        return str_replace("''", "'", $matches[1]);
    }

    return $value;
}

function normalizeFkAction(mixed $value): string
{
    $action = strtoupper(trim((string) $value));

    // MySQL 8.4's information_schema reports the declared RESTRICT action
    // as 'NO ACTION' (enforcement-equivalent); MariaDB reports 'RESTRICT'.
    // One vocabulary for the parity comparator: the declared intent.
    return $action === 'NO ACTION' ? 'RESTRICT' : ($action === '' ? 'RESTRICT' : $action);
}

function normalizeColumnType(string $type): string
{
    $type = strtolower(trim($type));
    $type = preg_replace('/\b(tinyint|smallint|mediumint|int|integer|bigint)\(\d+\)/', '$1', $type) ?? $type;
    $type = preg_replace('/\s+/', ' ', $type) ?? $type;

    return $type;
}

function normalizeColumnExtra(string $extra): string
{
    // MySQL reports DEFAULT_GENERATED for expression/current-time defaults;
    // MariaDB may omit that display-only token. The default value itself is
    // checked separately, while auto_increment and ON UPDATE remain semantic.
    $tokens = preg_split('/\s+/', strtolower(trim($extra))) ?: [];
    $tokens = array_values(array_filter($tokens, static fn (string $token): bool => $token !== '' && $token !== 'default_generated'));
    sort($tokens, SORT_STRING);

    return implode(' ', $tokens);
}

function normalizeGenerationExpression(string $expression): string
{
    // PM5-REM-02 (the open-application anchor's parity finding): MySQL 8.4
    // spells a generated column's expression with charset introducers
    // (_utf8mb4'…') and wraps the whole body — and the IN list — in
    // parentheses; MariaDB 11.4 reports the bare expression. The canonical
    // parity form carries no introducers, backticks, parentheses or
    // whitespace — the remaining tokens are the semantic vocabulary both
    // engines agree on, so a REAL semantic difference stays visible.
    $canonical = strtolower(trim($expression));
    $canonical = str_replace('_utf8mb4', '', $canonical);
    // MySQL also escapes the string literals' quotes as backslash-quote —
    // the introducer removal leaves the raw backslashes behind.
    $canonical = str_replace('\\', '', $canonical);
    $canonical = preg_replace('/[`()\s]/', '', $canonical) ?? $canonical;

    return $canonical;
}

function fetchRows(\mysqli $db, string $sql, string $schema): array
{
    $stmt = $db->prepare($sql);
    if (! $stmt) {
        fail('Unable to prepare metadata query: ' . $db->error);
    }

    $stmt->bind_param('s', $schema);
    if (! $stmt->execute()) {
        fail('Metadata query failed: ' . $stmt->error);
    }

    $result = $stmt->get_result();
    if ($result === false) {
        fail('Metadata query did not return a result set.');
    }

    $rows = $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

function sortedUnique(array $values): array
{
    $values = array_values(array_unique($values));
    sort($values, SORT_STRING);

    return $values;
}

$contractPath = optionValue($argv, '--contract', DEFAULT_CONTRACT);
$outputPath = optionValue($argv, '--output', null);
$contractJson = @file_get_contents((string) $contractPath);
if ($contractJson === false) {
    fail('Contract file not found: ' . (string) $contractPath);
}
$contract = json_decode($contractJson, true, 512, JSON_THROW_ON_ERROR);

$repositoryRoot = dirname(__DIR__, 2);
$discoveredMigrationFiles = glob($repositoryRoot . '/modules/*/Database/Migrations/*.php') ?: [];
$discoveredMigrationFiles = array_map(
    static fn (string $path): string => str_replace('\\', '/', substr($path, strlen($repositoryRoot) + 1)),
    $discoveredMigrationFiles,
);
sort($discoveredMigrationFiles, SORT_STRING);
$expectedMigrationFiles = $contract['migration_files'] ?? null;
if (! is_array($expectedMigrationFiles)) {
    fail('Contract is missing the migration_files inventory.');
}
sort($expectedMigrationFiles, SORT_STRING);
if ($discoveredMigrationFiles !== $expectedMigrationFiles) {
    $missing = array_values(array_diff($expectedMigrationFiles, $discoveredMigrationFiles));
    $unreviewed = array_values(array_diff($discoveredMigrationFiles, $expectedMigrationFiles));
    fail(sprintf(
        'Migration file inventory differs from the reviewed contract (missing: %s; new/unreviewed: %s). Update schema-contract.json deliberately.',
        $missing === [] ? 'none' : implode(', ', $missing),
        $unreviewed === [] ? 'none' : implode(', ', $unreviewed),
    ));
}

if (count($discoveredMigrationFiles) !== (int) ($contract['module_migration_file_count'] ?? -1)) {
    fail('module_migration_file_count does not match the reviewed migration inventory.');
}
$moduleTables = $contract['required_columns'] ?? [];
if (! is_array($moduleTables) || count($moduleTables) !== (int) ($contract['module_owned_table_count'] ?? -1)) {
    fail('module_owned_table_count does not match required_columns table ownership.');
}
$moduleColumnCount = array_sum(array_map(static fn (mixed $columns): int => is_array($columns) ? count($columns) : 0, $moduleTables));
if ($moduleColumnCount !== (int) ($contract['module_column_count'] ?? -1)) {
    fail('module_column_count does not match the reviewed required_columns manifest.');
}

$expectedBlobHashes = $contract['migration_blob_sha1'] ?? null;
if (! is_array($expectedBlobHashes) || count($expectedBlobHashes) !== count($expectedMigrationFiles)) {
    fail('Contract must contain one migration_blob_sha1 fingerprint for every reviewed migration file.');
}
$missingFingerprints = array_values(array_diff($expectedMigrationFiles, array_keys($expectedBlobHashes)));
$extraFingerprints = array_values(array_diff(array_keys($expectedBlobHashes), $expectedMigrationFiles));
if ($missingFingerprints !== [] || $extraFingerprints !== []) {
    fail(sprintf(
        'Migration fingerprint inventory mismatch (missing: %s; unreviewed: %s).',
        $missingFingerprints === [] ? 'none' : implode(', ', $missingFingerprints),
        $extraFingerprints === [] ? 'none' : implode(', ', $extraFingerprints),
    ));
}

foreach ($expectedMigrationFiles as $relativePath) {
    $absolutePath = $repositoryRoot . '/' . $relativePath;
    $contents = @file_get_contents($absolutePath);
    if ($contents === false) {
        fail('Unable to read migration for fingerprint check: ' . $relativePath);
    }
    $actualSha = gitBlobSha1($contents);
    $expectedSha = (string) $expectedBlobHashes[$relativePath];
    if (! hash_equals($expectedSha, $actualSha)) {
        fail(sprintf(
            'Migration source changed since the reviewed contract: %s (expected blob %s, got %s). Review the migration and regenerate the contract deliberately.',
            $relativePath,
            $expectedSha,
            $actualSha,
        ));
    }
}

if (hasFlag($argv, '--check-only')) {
    printf(
        "MIGRATION CONTRACT PASSED: %d migration files fingerprinted; %d module tables; %d module columns; source commit %s.\n",
        count($discoveredMigrationFiles),
        (int) $contract['module_owned_table_count'],
        (int) $contract['module_column_count'],
        (string) ($contract['source_commit'] ?? 'unknown'),
    );
    exit(0);
}

$host = getenv('FONTMARKET_DB_HOST') ?: getenv('DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('FONTMARKET_DB_PORT') ?: getenv('DB_PORT') ?: 3306);
$user = getenv('FONTMARKET_DB_USER') ?: getenv('DB_USER') ?: 'root';
$password = getenv('FONTMARKET_DB_PASSWORD') ?: getenv('DB_PASSWORD') ?: '';
$database = getenv('FONTMARKET_DB_NAME') ?: getenv('DB_NAME') ?: 'fontmarket_ci';

if (! extension_loaded('mysqli')) {
    fail('PHP mysqli extension is required. Install/enable ext-mysqli.');
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    $db = new mysqli($host, $user, $password, $database, $port);
    $db->set_charset('utf8mb4');
} catch (mysqli_sql_exception $exception) {
    fail(sprintf('Database connection %s:%d/%s failed: %s', $host, $port, $database, $exception->getMessage()));
}

$tables = fetchRows(
    $db,
    "SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
    $database,
);
$tableMetadata = [];
foreach ($tables as $tableRow) {
    $tableMetadata[(string) $tableRow['TABLE_NAME']] = [
        'engine' => strtoupper((string) ($tableRow['ENGINE'] ?? '')),
        'collation' => strtolower((string) ($tableRow['TABLE_COLLATION'] ?? '')),
    ];
}
$tableNames = array_map(static fn (array $row): string => (string) $row['TABLE_NAME'], $tables);
$tableNames = sortedUnique($tableNames);
$missingTables = array_values(array_diff($contract['expected_tables'] ?? [], $tableNames));
$extraTables = array_values(array_diff($tableNames, $contract['expected_tables'] ?? []));

$columns = fetchRows(
    $db,
    'SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, '
        . 'CHARACTER_MAXIMUM_LENGTH, CHARACTER_SET_NAME, COLLATION_NAME, NUMERIC_PRECISION, NUMERIC_SCALE, DATETIME_PRECISION, GENERATION_EXPRESSION '
        . 'FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION',
    $database,
);

$indexes = fetchRows(
    $db,
    'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE, COLLATION '
        . 'FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX',
    $database,
);

$foreignKeys = fetchRows(
    $db,
    'SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, '
        . 'k.ORDINAL_POSITION, r.UPDATE_RULE, r.DELETE_RULE '
        . 'FROM information_schema.KEY_COLUMN_USAGE k '
        . 'LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r '
        . 'ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME '
        . 'WHERE k.CONSTRAINT_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL '
        . 'ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
    $database,
);

$checks = [];
try {
    $checks = fetchRows(
        $db,
        'SELECT tc.TABLE_NAME, cc.CHECK_CLAUSE FROM information_schema.TABLE_CONSTRAINTS tc '
            . 'JOIN information_schema.CHECK_CONSTRAINTS cc '
            . 'ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME '
            . 'WHERE tc.CONSTRAINT_SCHEMA = ? AND tc.CONSTRAINT_TYPE = \'CHECK\' ORDER BY tc.TABLE_NAME, cc.CHECK_CLAUSE',
        $database,
    );
} catch (mysqli_sql_exception $exception) {
    fail('Cannot inspect CHECK constraints on this server: ' . $exception->getMessage());
}

$schema = [];
foreach ($tableNames as $tableName) {
    $schema[$tableName] = [
        'engine' => $tableMetadata[$tableName]['engine'] ?? '',
        'collation' => $tableMetadata[$tableName]['collation'] ?? '',
        'columns' => [],
        'indexes' => [],
        'foreign_keys' => [],
        'check_constraints' => [],
    ];
}

foreach ($columns as $column) {
    $table = (string) $column['TABLE_NAME'];
    $schema[$table]['columns'][] = [
        'name' => (string) $column['COLUMN_NAME'],
        'position' => (int) $column['ORDINAL_POSITION'],
        'data_type' => strtolower((string) $column['DATA_TYPE']),
        'column_type' => normalizeColumnType((string) $column['COLUMN_TYPE']),
        'nullable' => strtoupper((string) $column['IS_NULLABLE']) === 'YES',
        'default' => normalizeDefault($column['COLUMN_DEFAULT']),
        'extra' => normalizeColumnExtra((string) $column['EXTRA']),
        'character_maximum_length' => $column['CHARACTER_MAXIMUM_LENGTH'] === null ? null : (int) $column['CHARACTER_MAXIMUM_LENGTH'],
        'character_set' => $column['CHARACTER_SET_NAME'] === null ? null : strtolower((string) $column['CHARACTER_SET_NAME']),
        'collation' => $column['COLLATION_NAME'] === null ? null : strtolower((string) $column['COLLATION_NAME']),
        'numeric_precision' => $column['NUMERIC_PRECISION'] === null ? null : (int) $column['NUMERIC_PRECISION'],
        'numeric_scale' => $column['NUMERIC_SCALE'] === null ? null : (int) $column['NUMERIC_SCALE'],
        'datetime_precision' => $column['DATETIME_PRECISION'] === null ? null : (int) $column['DATETIME_PRECISION'],
        'generated' => trim((string) $column['GENERATION_EXPRESSION']) !== '',
        'generation_expression' => normalizeGenerationExpression((string) $column['GENERATION_EXPRESSION']),
    ];
}

$indexGroups = [];
foreach ($indexes as $index) {
    $key = (string) $index['TABLE_NAME'] . "\0" . (string) $index['INDEX_NAME'];
    $indexGroups[$key]['table'] = (string) $index['TABLE_NAME'];
    $indexGroups[$key]['unique'] = (int) $index['NON_UNIQUE'] === 0;
    $indexGroups[$key]['primary'] = (string) $index['INDEX_NAME'] === 'PRIMARY';
    $indexGroups[$key]['type'] = strtoupper((string) $index['INDEX_TYPE']);
    $indexGroups[$key]['columns'][] = [
        'name' => $index['COLUMN_NAME'] === null ? null : (string) $index['COLUMN_NAME'],
        'prefix_length' => $index['SUB_PART'] === null ? null : (int) $index['SUB_PART'],
        'direction' => $index['COLLATION'] === null ? null : strtoupper((string) $index['COLLATION']),
    ];
}
foreach ($indexGroups as $index) {
    $schema[$index['table']]['indexes'][] = [
        'unique' => $index['unique'],
        'primary' => $index['primary'],
        'type' => $index['type'],
        'columns' => $index['columns'],
    ];
}

$fkGroups = [];
foreach ($foreignKeys as $foreignKey) {
    $key = implode("\0", [
        (string) $foreignKey['TABLE_NAME'],
        (string) $foreignKey['CONSTRAINT_NAME'],
        (string) $foreignKey['REFERENCED_TABLE_NAME'],
        (string) ($foreignKey['UPDATE_RULE'] ?? 'RESTRICT'),
        (string) ($foreignKey['DELETE_RULE'] ?? 'RESTRICT'),
    ]);
    $fkGroups[$key]['table'] = (string) $foreignKey['TABLE_NAME'];
    $fkGroups[$key]['referenced_table'] = (string) $foreignKey['REFERENCED_TABLE_NAME'];
    // FK action vocabulary normalized per engine representation (see
    // normalizeFkAction): MySQL's 'NO ACTION' == MariaDB's 'RESTRICT'.
    $fkGroups[$key]['on_update'] = normalizeFkAction($foreignKey['UPDATE_RULE'] ?? 'RESTRICT');
    $fkGroups[$key]['on_delete'] = normalizeFkAction($foreignKey['DELETE_RULE'] ?? 'RESTRICT');
    $fkGroups[$key]['columns'][] = [
        'column' => (string) $foreignKey['COLUMN_NAME'],
        'referenced_column' => (string) $foreignKey['REFERENCED_COLUMN_NAME'],
        'position' => (int) $foreignKey['ORDINAL_POSITION'],
    ];
}
foreach ($fkGroups as $foreignKey) {
    $schema[$foreignKey['table']]['foreign_keys'][] = [
        'columns' => $foreignKey['columns'],
        'referenced_table' => $foreignKey['referenced_table'],
        'on_update' => $foreignKey['on_update'],
        'on_delete' => $foreignKey['on_delete'],
    ];
}

foreach ($checks as $check) {
    $clause = strtolower(trim(preg_replace('/\s+/', ' ', (string) $check['CHECK_CLAUSE']) ?? (string) $check['CHECK_CLAUSE']));
    $schema[(string) $check['TABLE_NAME']]['check_constraints'][] = $clause;
}

foreach ($schema as &$tableSchema) {
    usort($tableSchema['columns'], static fn (array $a, array $b): int => $a['position'] <=> $b['position']);
    usort($tableSchema['indexes'], static function (array $a, array $b): int {
        return strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR));
    });
    usort($tableSchema['foreign_keys'], static function (array $a, array $b): int {
        return strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR));
    });
    $tableSchema['check_constraints'] = sortedUnique($tableSchema['check_constraints']);
}
unset($tableSchema);

$violations = [];
foreach ($missingTables as $table) {
    $violations[] = "missing required table: {$table}";
}
foreach ($extraTables as $table) {
    // Extra table failures are deliberate: the clean schema must be fully accounted for.
    $violations[] = "unexpected table: {$table}";
}

foreach (($contract['required_columns'] ?? []) as $table => $requiredColumns) {
    if (! isset($schema[$table])) {
        continue;
    }

    $actualColumns = array_column($schema[$table]['columns'], 'name');
    foreach (array_diff($requiredColumns, $actualColumns) as $column) {
        $violations[] = "missing repository-critical column: {$table}.{$column}";
    }
}

if (($contract['exact_module_columns'] ?? false) === true) {
    foreach (($contract['required_columns'] ?? []) as $table => $expectedColumns) {
        if (! isset($schema[$table])) {
            continue;
        }

        $actualColumns = array_column($schema[$table]['columns'], 'name');
        $unexpected = array_values(array_diff($actualColumns, $expectedColumns));

        foreach ($unexpected as $column) {
            $violations[] = "unexpected module column: {$table}.{$column} (update the reviewed migration contract)";
        }
    }
}

foreach (($contract['required_column_rules'] ?? []) as $table => $columnRules) {
    foreach ($columnRules as $columnName => $rule) {
        $actual = null;
        foreach (($schema[$table]['columns'] ?? []) as $candidate) {
            if ($candidate['name'] === $columnName) {
                $actual = $candidate;
                break;
            }
        }
        if ($actual === null) {
            // The required_columns map already reports the missing field.
            continue;
        }

        $checks = [
            'data_type' => $rule['data_type'] ?? null,
            'nullable' => $rule['nullable'] ?? null,
            'default' => array_key_exists('default', $rule) ? normalizeDefault($rule['default']) : null,
            'character_maximum_length' => $rule['character_maximum_length'] ?? null,
        ];
        foreach ($checks as $property => $expected) {
            if ($expected === null && ! array_key_exists($property, $rule)) {
                continue;
            }
            if ($actual[$property] !== $expected) {
                $violations[] = sprintf(
                    'column contract mismatch: %s.%s.%s expected %s, got %s',
                    $table,
                    $columnName,
                    $property,
                    var_export($expected, true),
                    var_export($actual[$property], true),
                );
            }
        }

        if (array_key_exists('unsigned', $rule)) {
            $isUnsigned = str_contains($actual['column_type'], 'unsigned');
            if ($isUnsigned !== (bool) $rule['unsigned']) {
                $violations[] = sprintf(
                    'column contract mismatch: %s.%s.unsigned expected %s, got %s',
                    $table,
                    $columnName,
                    var_export((bool) $rule['unsigned'], true),
                    var_export($isUnsigned, true),
                );
            }
        }
    }
}

foreach (($contract['required_primary_keys'] ?? []) as $required) {
    $found = false;
    foreach (($schema[$required['table']]['indexes'] ?? []) as $index) {
        $actualColumns = array_column($index['columns'], 'name');
        if ($index['primary'] && $actualColumns === $required['columns']) {
            $found = true;
            break;
        }
    }
    if (! $found) {
        $violations[] = 'missing PRIMARY KEY: ' . $required['table'] . '(' . implode(',', $required['columns']) . ')';
    }
}

foreach (($contract['required_unique_indexes'] ?? []) as $required) {
    $found = false;
    foreach (($schema[$required['table']]['indexes'] ?? []) as $index) {
        $actualColumns = array_column($index['columns'], 'name');
        $hasPrefixColumns = count(array_filter(
            $index['columns'],
            static fn (array $column): bool => $column['prefix_length'] !== null,
        )) > 0;
        if ($index['unique'] && ! $hasPrefixColumns && $actualColumns === $required['columns']) {
            $found = true;
            break;
        }
    }
    if (! $found) {
        $violations[] = 'missing UNIQUE index: ' . $required['table'] . '(' . implode(',', $required['columns']) . ')';
    }
}

foreach (($contract['required_indexes'] ?? []) as $required) {
    $found = false;
    foreach (($schema[$required['table']]['indexes'] ?? []) as $index) {
        $actualColumns = array_column($index['columns'], 'name');
        $prefixMatches = array_slice($actualColumns, 0, count($required['columns'])) === $required['columns'];
        $typeMatches = ! isset($required['type']) || strtoupper((string) $required['type']) === $index['type'];
        if ($prefixMatches && $typeMatches) {
            $found = true;
            break;
        }
    }
    if (! $found) {
        $type = isset($required['type']) ? ' ' . strtoupper((string) $required['type']) : '';
        $violations[] = 'missing' . $type . ' index: ' . $required['table'] . '(' . implode(',', $required['columns']) . ')';
    }
}

foreach (($contract['required_foreign_keys'] ?? []) as $required) {
    $found = false;
    foreach (($schema[$required['table']]['foreign_keys'] ?? []) as $foreignKey) {
        if (count($foreignKey['columns']) !== 1) {
            continue;
        }
        $column = $foreignKey['columns'][0];
        if ($column['column'] === $required['column']
            && $foreignKey['referenced_table'] === $required['referenced_table']
            && $column['referenced_column'] === $required['referenced_column']) {
            $found = true;
            break;
        }
    }
    if (! $found) {
        $violations[] = sprintf(
            'missing FOREIGN KEY: %s.%s -> %s.%s',
            $required['table'],
            $required['column'],
            $required['referenced_table'],
            $required['referenced_column'],
        );
    }
}

foreach (($contract['known_gaps'] ?? []) as $gap) {
    fwrite(STDERR, sprintf(
        "KNOWN SCHEMA GAP [%s] [%s] %s: %s\n",
        (string) ($gap['id'] ?? 'UNTRACKED'),
        (string) ($gap['severity'] ?? 'INFO'),
        (string) ($gap['table'] ?? 'unknown table'),
        (string) ($gap['description'] ?? 'No description supplied.'),
    ));
}

$snapshot = [
    'contract_version' => (int) ($contract['contract_version'] ?? 1),
    'database' => $database,
    'server_version' => (string) $db->server_info,
    'tables' => $schema,
];
$canonical = json_encode([
    'contract_version' => $snapshot['contract_version'],
    'tables' => $snapshot['tables'],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
$snapshot['sha256'] = hash('sha256', $canonical);
$snapshotJson = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

if ($outputPath !== null) {
    $directory = dirname($outputPath);
    if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
        fail('Unable to create output directory: ' . $directory);
    }
    if (file_put_contents($outputPath, $snapshotJson) === false) {
        fail('Unable to write schema snapshot: ' . $outputPath);
    }
}

if ($violations !== []) {
    foreach ($violations as $violation) {
        fwrite(STDERR, " - {$violation}\n");
    }
    fail(sprintf('%d contract violation(s) on %s %s.', count($violations), $db->host_info, $db->server_info));
}

printf(
    "SCHEMA CONTRACT PASSED: %d tables, %d unique indexes, %d foreign keys; server %s; fingerprint %s\n",
    count($schema),
    array_sum(array_map(static fn (array $table): int => count(array_filter($table['indexes'], static fn (array $index): bool => $index['unique'])), $schema)),
    array_sum(array_map(static fn (array $table): int => count($table['foreign_keys']), $schema)),
    $db->server_info,
    $snapshot['sha256'],
);
