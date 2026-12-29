<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\License;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Config\Services;
use Modules\License\Application\CreateTemplate;
use Modules\License\Application\DeactivateTemplate;
use Modules\License\Application\UpdateTemplate;
use Modules\License\Infrastructure\Models\LicenseTemplatesModel;
use Modules\License\Infrastructure\Repositories\LicenseTemplateRepository;
use RuntimeException;
use Tests\Support\TestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-ADM-01): the three License template commands
 * commit their business row and their audit row in ONE AtomicTransaction
 * boundary — a FAILING audit write rolls the business row back (before
 * the fix each command committed the row FIRST and appended the audit row
 * after: an audit failure left a committed, unaudited privileged
 * mutation). The lanes run on the REAL repository over the shared tests
 * database so the rollback is physical, never asserted on a fake.
 *
 * @covers PM5-ADM-01
 */
final class TemplateCommandsBoundaryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\License';

    protected function setUp(): void
    {
        parent::setUp();

        // The unit harness never fires pre_system — the module service
        // registrar chain must run for service('auditWriter') to resolve
        // (the standing harness gap idiom; registerModules is idempotent).
        \Config\Services::registerModules();

        $this->actAsAdmin();
    }

    protected function tearDown(): void
    {
        Services::resetSingle('authorizer');
        Services::resetSingle('auditWriter');

        parent::tearDown();
    }

    public function testAFailedAuditRowRollsTheCreateBack(): void
    {
        $this->injectFailingAudit();

        try {
            $this->create()->handle(self::createInput());
            self::fail('The failing audit write must roll the create back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        self::assertSame(
            0,
            db()->table('license_templates')->where('slug', 'boundary-template')->countAllResults(),
            'PM5-ADM-01: no template row lands when its audit row cannot.',
        );
    }

    public function testAFailedAuditRowRollsTheUpdateBack(): void
    {
        $stored = $this->create()->handle(self::createInput());

        $this->injectFailingAudit();

        try {
            $this->update()->handle($stored, self::createInput() + ['name' => 'Renamed Template', 'slug' => 'renamed-template']);
            self::fail('The failing audit write must roll the update back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        $row = db()->table('license_templates')->where('id', $stored)->get()->getRowArray();

        self::assertNotNull($row);
        self::assertSame('Boundary Template', $row['name'], 'the update never landed without its audit row.');
    }

    public function testAFailedAuditRowRollsTheDeactivationBack(): void
    {
        $stored = $this->create()->handle(self::createInput());

        $this->injectFailingAudit();

        try {
            $this->deactivate()->handle($stored);
            self::fail('The failing audit write must roll the deactivation back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        $row = db()->table('license_templates')->where('id', $stored)->get()->getRowArray();

        self::assertNotNull($row);
        self::assertSame('1', (string) $row['is_active'], 'the deactivation never landed without its audit row.');
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

    private function create(): CreateTemplate
    {
        return new CreateTemplate($this->templates());
    }

    private function update(): UpdateTemplate
    {
        return new UpdateTemplate($this->templates());
    }

    private function deactivate(): DeactivateTemplate
    {
        return new DeactivateTemplate($this->templates());
    }

    private function templates(): LicenseTemplateRepository
    {
        return new LicenseTemplateRepository(model(LicenseTemplatesModel::class));
    }

    private function injectFailingAudit(): void
    {
        Services::resetSingle('auditWriter');
        Services::injectMock('auditWriter', new class () implements AuditWriterInterface {
            public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
            {
                throw new RuntimeException('audit_logs insert failed (boundary lane)');
            }
        });
    }

    private function actAsAdmin(): void
    {
        Services::resetSingle('authorizer');
        Services::injectMock(
            'authorizer',
            Authorizer::forActor(
                new ActorContext(
                    1,
                    'admin@example.test',
                    ['admin'],
                    [Permissions::ADMIN_SETTINGS_MANAGE],
                    'req_template_boundary',
                ),
            ),
        );
    }

    /**
     * @return array{name: string, slug: string, description: string, usageLimits: array<string, int|null>}
     */
    private static function createInput(): array
    {
        return [
            'name'        => 'Boundary Template',
            'slug'         => 'boundary-template',
            'description' => 'Fixture',
            'usageLimits' => [],
        ];
    }
}
