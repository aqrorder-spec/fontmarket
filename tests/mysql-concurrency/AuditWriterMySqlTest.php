<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Common\Authorization\ActorContext;
use Modules\Admin\Infrastructure\Audit\DatabaseAuditWriter;
use Modules\Admin\Infrastructure\Repositories\DatabaseAuditLogRepository;
use Modules\Admin\Config\AdminRules;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-ADM-02) on the REAL engine: a multibyte
 * character straddling the truncation byte lands on MySQL 8.4 STRICT
 * mode — before the fix `substr()` split the character and the INSERT
 * died with `Incorrect string value` (the audit row LOST, the caller's
 * transaction poisoned). After the fix the stored context is decodable
 * JSON on a character boundary and the row lands.
 *
 * @covers PM5-ADM-02
 */
final class AuditWriterMySqlTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testAStraddlingContextLandsOnMysqlStrictMode(): void
    {
        $sqlMode = (string) db()->query('SELECT @@sql_mode')->getRowArray()['@@sql_mode'] ?? '';

        self::assertStringContainsString('STRICT_TRANS_TABLES', $sqlMode, 'the lane is only evidence under strict mode.');

        $writer = new DatabaseAuditWriter(
            new DatabaseAuditLogRepository(db()),
            service('clock'),
            new ActorContext(7, 'audit-writer@example.test', ['admin'], [], 'req_pm5n02'),
        );

        // The serialized context exceeds the budget with é (2 bytes)
        // characters — byte 4096 lands mid-é on the raw-substr path.
        $writer->record(
            'catalog.product_published',
            'product',
            42,
            ['note' => str_repeat('é', 2100)],
        );

        $row = db()->table('audit_logs')->where('action', 'catalog.product_published')->orderBy('id', 'DESC')->get()->getFirstRow('array');

        self::assertNotNull($row, 'the audit row LANDS on strict mode (the pre-fix split-mb insert died with `Incorrect string value`).');

        $stored = (string) ($row['context'] ?? '');

        self::assertLessThanOrEqual(AdminRules::MAX_CONTEXT_BYTES, strlen($stored), 'the envelope fits the byte budget.');
        self::assertTrue(mb_check_encoding($stored, 'UTF-8'), 'the stored context is valid UTF-8 — never a split multibyte character.');

        $decoded = json_decode($stored, true);

        self::assertIsArray($decoded, 'the truncated context is decodable JSON.');
        self::assertTrue($decoded['_truncated'] === true);
        self::assertArrayHasKey('preview', $decoded);
        self::assertTrue(mb_check_encoding((string) $decoded['preview'], 'UTF-8'));
    }
}
