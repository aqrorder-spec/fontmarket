<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Notification;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Time\SystemClock;
use Modules\Notification\Application\Commands\TemplateCrud;
use Modules\Notification\Infrastructure\Repositories\NotificationTemplateRepository;
use RuntimeException;
use Tests\Support\TestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-ADM-01): TemplateCrud's upsert and toggle
 * commit their template writes and the audit row in ONE AtomicTransaction
 * boundary — a FAILING audit write rolls the template write back (before
 * the fix the writes landed first, the audit row after). Runs on the REAL
 * repository over the shared tests database so the rollback is physical.
 *
 * PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the commands OWN their permission —
 * NOTIFICATION_TEMPLATES_MANAGE at the command boundary, from the actor
 * context (a bare actorId string carries no groups).
 *
 * @covers PM5-ADM-01 PM5-ADM-04
 */
final class TemplateCrudBoundaryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Notification';

    private const KEY = 'email.boundary_lane';

    protected function setUp(): void
    {
        parent::setUp();
    }

    public function testAFailedAuditRowRollsTheUpsertBack(): void
    {
        $crud = new TemplateCrud($this->templates(), new ThrowingCrudAuditWriter());

        try {
            $crud->upsert(self::admin(), self::KEY, 'Boundary lane', 'Subject', '<p>Body</p>', true);
            self::fail('The failing audit write must roll the upsert back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        self::assertSame(
            0,
            db()->table('notification_templates')->where('template_key', self::KEY)->countAllResults(),
            'PM5-ADM-01: no template row lands when its audit row cannot.',
        );
    }

    public function testAFailedAuditRowRollsTheToggleBack(): void
    {
        $stored = $this->stageTemplate(true);

        $crud = new TemplateCrud($this->templates(), new ThrowingCrudAuditWriter());

        try {
            $crud->toggleActive(self::admin(), self::KEY, false);
            self::fail('The failing audit write must roll the toggle back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        $row = db()->table('notification_templates')->where('id', $stored)->get()->getRowArray();

        self::assertNotNull($row);
        self::assertSame('1', (string) $row['is_active'], 'the deactivation never landed without its audit row.');
    }

    // ----------------------------------------------------------------
    // PM5-ADM-04: the commands own the permission gate
    // ----------------------------------------------------------------

    public function testABuyerActorIsRefusedAtTheUpsertBoundary(): void
    {
        $buyer = new ActorContext(
            21,
            'buyer@example.test',
            ['buyer'],
            [Permissions::CHECKOUT_EXECUTE],
            'req_crud_gate',
        );

        $crud = new TemplateCrud($this->templates(), new NullCrudAuditWriter());

        $this->expectException(AuthorizationDeniedException::class);

        $crud->upsert($buyer, self::KEY, 'Buyer Template', 'Subject', '<p>Body</p>', true);
    }

    public function testABuyerActorIsRefusedAtTheToggleBoundary(): void
    {
        $stored = $this->stageTemplate(true);

        $buyer = new ActorContext(
            21,
            'buyer@example.test',
            ['buyer'],
            [Permissions::CHECKOUT_EXECUTE],
            'req_crud_gate',
        );

        $crud = new TemplateCrud($this->templates(), new NullCrudAuditWriter());

        $this->expectException(AuthorizationDeniedException::class);

        $crud->toggleActive($buyer, self::KEY, false);
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the commands take the ACTOR
     * CONTEXT — the lane stages the admin the command gate needs
     * (NOTIFICATION_TEMPLATES_MANAGE).
     */
    private static function admin(): ActorContext
    {
        return new ActorContext(
            7,
            'admin@example.test',
            ['admin'],
            [Permissions::NOTIFICATION_TEMPLATES_MANAGE],
            'req_crud_boundary',
        );
    }

    private function templates(): NotificationTemplateRepository
    {
        return new NotificationTemplateRepository(db(), new SystemClock());
    }

    private function stageTemplate(bool $isActive): int
    {
        db()->table('notification_templates')->insert([
            'template_key' => self::KEY,
            'name'         => 'Boundary lane',
            'subject'      => 'Subject',
            'body_html'    => '<p>Body</p>',
            'version'      => 1,
            'is_active'    => $isActive ? 1 : 0,
            'locale'       => 'en',
            'created_at'   => '2026-12-29 12:00:00',
            'updated_at'   => '2026-12-29 12:00:00',
        ]);

        return (int) db()->insertID();
    }
}

final class ThrowingCrudAuditWriter implements AuditWriterInterface
{
    public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
    {
        throw new RuntimeException('audit_logs insert failed (boundary lane)');
    }
}

final class NullCrudAuditWriter implements AuditWriterInterface
{
    public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
    {
        // The gate lane never reaches the audit write (refusal first).
    }
}
