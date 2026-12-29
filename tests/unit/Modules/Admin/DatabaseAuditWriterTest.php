<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Admin;

use Common\Authorization\ActorContext;
use Modules\Admin\Config\AdminRules;
use Modules\Admin\Domain\Contracts\AuditLogRepositoryInterface;
use Modules\Admin\Domain\Entities\AuditLogEntry;
use Modules\Admin\Infrastructure\Audit\DatabaseAuditWriter;
use Tests\Support\Admin\FixedClock;
use Tests\Support\Admin\InMemoryAuditLogRepository;
use Tests\Support\TestCase;

/**
 * DatabaseAuditWriter unit lane (ADM; ADR-0012; WAV-01 authored-only).
 *
 * Covers the write-path contract:
 *  - context scrubbing removes every key matching AdminRules::CONTEXT_SCRUB_PATTERN
 *    (recursively — nested sensitive keys too);
 *  - oversized serialized context is truncated to AdminRules::MAX_CONTEXT_BYTES;
 *  - the actor stamp (id, groups, correlation id) comes from the CURRENT
 *    ActorContext — and nulls when the actor is a guest / context absent;
 *  - insert failures are NEVER swallowed (transactional integrity, invariant
 *    13/15 analogue).
 *
 * @covers AUTH-005 ADM (audit writer scrubbing, actor context, failure propagation)
 */
final class DatabaseAuditWriterTest extends TestCase
{
    private InMemoryAuditLogRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new InMemoryAuditLogRepository();
    }

    private function writer(?ActorContext $actor = null): DatabaseAuditWriter
    {
        return new DatabaseAuditWriter($this->repository, new FixedClock(), $actor);
    }

    private function soleEntry(): AuditLogEntry
    {
        self::assertCount(1, $this->repository->rows, 'Exactly one audit row should have been appended.');

        return $this->repository->rows[0];
    }

    /**
     * @return array<string, mixed>|null decoded stored context
     */
    private function soleContext(): array|string|null
    {
        $entry = $this->soleEntry();

        if ($entry->contextJson === null) {
            return null;
        }

        $decoded = json_decode($entry->contextJson, true);

        return is_array($decoded) ? $decoded : $entry->contextJson;
    }

    public function testSensitiveContextKeysAreScrubbed(): void
    {
        $this->writer($this->actorContext())->record('settings.updated', 'settings', 'smtp', [
            'user_id'        => 7,
            'amount'         => 1500,
            'password'       => 'hunter2',
            'secret_code'    => 'abc',
            'token'          => 'tkn',
            'signature'      => 'sig',
            'authorization'  => 'Bearer x',
            'url'            => 'https://presigned.example',
            'cookie'         => 'sid',
            'nested'          => [
                'note'      => 'kept',
                'auth_token' => 'scrubbed-key',
            ],
        ]);

        $context = $this->soleContext();

        self::assertIsArray($context);
        self::assertArrayHasKey('user_id', $context);
        self::assertArrayHasKey('amount', $context);
        self::assertSame(1500, $context['amount']);

        foreach (['password', 'secret_code', 'token', 'signature', 'authorization', 'url', 'cookie'] as $gone) {
            self::assertArrayNotHasKey($gone, $context, sprintf('Key "%s" must be scrubbed.', $gone));
        }

        self::assertArrayHasKey('nested', $context, 'Non-sensitive parents survive the scrub.');
        self::assertSame('kept', $context['nested']['note']);
        self::assertArrayNotHasKey('auth_token', $context['nested'], 'Nested sensitive keys are scrubbed too.');
    }

    public function testOversizedContextIsTruncatedToTheByteBudget(): void
    {
        $this->writer($this->actorContext())->record('catalog.product_published', 'product', 42, [
            'blob' => str_repeat('a', 8192),
        ]);

        $entry = $this->soleEntry();

        self::assertNotNull($entry->contextJson);
        self::assertLessThanOrEqual(
            AdminRules::MAX_CONTEXT_BYTES,
            strlen($entry->contextJson),
            'Serialized context never exceeds the byte budget.',
        );

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-02): the over-budget context now
        // lands as the DECODABLE truncation envelope — the raw prefix
        // moved inside "preview" (a split multibyte character would make
        // MySQL strict mode reject the row).
        $decoded = json_decode($entry->contextJson, true);
        self::assertIsArray($decoded, 'The truncated context is decodable JSON.');
        self::assertTrue($decoded['_truncated'] === true);
        self::assertStringStartsWith('{"blob":"aaa', (string) $decoded['preview'], 'Truncation keeps the prefix.');
    }

    // ----------------------------------------------------------------
    // PM5-REM-02 (PM-AUD-05 PM5-ADM-02): the oversized truncation stays
    // DECODABLE JSON on a character boundary — MySQL strict mode then
    // accepts the row.
    // ----------------------------------------------------------------

    public function testAContextAtTheByteBudgetIsStoredWhole(): void
    {
        // A serialized context of EXACTLY the budget: `{"note":"aaa..."}` =
        // 9 + N + 2 bytes — N = MAX_CONTEXT_BYTES - 11 lands on 4096 exactly.
        $fill    = AdminRules::MAX_CONTEXT_BYTES - 11;
        $context = ['note' => str_repeat('a', $fill)];

        self::assertSame(AdminRules::MAX_CONTEXT_BYTES, strlen((string) json_encode($context)));

        $this->writer($this->actorContext())->record('catalog.product_published', 'product', 42, $context);

        $entry = $this->soleEntry();

        self::assertNotNull($entry->contextJson);
        self::assertSame(AdminRules::MAX_CONTEXT_BYTES, strlen($entry->contextJson), 'A context at exactly the budget is stored whole.');
        self::assertIsArray(json_decode($entry->contextJson, true), 'stored verbatim as decodable JSON — no marker.');
        self::assertSame($context['note'], json_decode($entry->contextJson, true)['note']);
    }

    public function testAnOversizedContextIsTruncatedOnACharacterBoundaryAsDecodableJson(): void
    {
        // The serialized JSON exceeds the budget AND a multibyte character
        // (é = 2 bytes) straddles byte 4096: the stored value must be
        // decodable JSON with the truncation marker, on a CHARACTER
        // boundary (never a split multibyte char — MySQL strict mode
        // rejects those rows with `Incorrect string value`).
        $json = json_encode(['note' => str_repeat('é', 2100)], JSON_UNESCAPED_UNICODE);

        self::assertGreaterThan(AdminRules::MAX_CONTEXT_BYTES, strlen($json));

        $this->writer($this->actorContext())->record('catalog.product_published', 'product', 42, ['note' => str_repeat('é', 2100)]);

        $entry = $this->soleEntry();

        self::assertNotNull($entry->contextJson);
        self::assertLessThanOrEqual(AdminRules::MAX_CONTEXT_BYTES, strlen($entry->contextJson), 'the envelope fits the byte budget.');

        // Decodable JSON with the truncation marker.
        $decoded = json_decode($entry->contextJson, true);
        self::assertIsArray($decoded, 'the truncated context is decodable JSON, not a raw prefix.');
        self::assertTrue($decoded['_truncated'] === true);
        self::assertArrayHasKey('preview', $decoded);

        // The preview itself is valid UTF-8 ending on a character boundary.
        self::assertTrue(mb_check_encoding((string) $decoded['preview'], 'UTF-8'), 'the preview never splits a multibyte character.');
        self::assertTrue(mb_check_encoding($entry->contextJson, 'UTF-8'), 'the whole stored context is valid UTF-8.');
    }

    public function testActorContextIsCapturedFromTheCurrentActor(): void
    {
        $actor = $this->actorContext(7, ['admin', 'buyer'], [], 'req_test');

        $this->writer($actor)->record('user.impersonated', 'user', 9, ['reason' => 'support']);

        $entry = $this->soleEntry();

        self::assertSame(7, $entry->actorId);
        self::assertSame(['admin', 'buyer'], $entry->actorGroups, 'Group context is stamped for privilege-abuse audits.');
        self::assertSame('req_test', $entry->correlationId);
    }

    public function testGuestActorYieldsNullAuditStamp(): void
    {
        $this->writer(null)->record('auth.login_failed', 'session', null, ['attempts' => 1]);

        $entry = $this->soleEntry();

        self::assertNull($entry->actorId, 'Guest actions carry no actor id.');
        self::assertSame([], $entry->actorGroups);
        self::assertNull($entry->correlationId);
    }

    public function testEmptyContextIsStoredAsNull(): void
    {
        $this->writer($this->actorContext())->record('user.logged_out', 'session', 7);

        self::assertNull($this->soleEntry()->contextJson, 'No context → null column, not "[]".');
    }

    public function testInsertFailureIsNeverSwallowed(): void
    {
        $failing = new class () implements AuditLogRepositoryInterface {
            public function insert(AuditLogEntry $entry): void
            {
                throw new \RuntimeException('audit_logs insert failed (must propagate)');
            }

            public function list(array $filters, \Common\Pagination\PageRequest $page): \Common\Pagination\PageResult
            {
                return new \Common\Pagination\PageResult([], $page->page, $page->perPage, 0);
            }

            public function countByAction(\DateTimeImmutable $since): array
            {
                return [];
            }
        };

        $writer = new DatabaseAuditWriter($failing, new FixedClock(), $this->actorContext());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('audit_logs insert failed');

        // A swallowed failure would fork the audit trail from the business
        // write it guards (invariant 13/15 analogue).
        $writer->record('settings.updated', 'settings', 'smtp', ['user_id' => 7]);
    }
}
