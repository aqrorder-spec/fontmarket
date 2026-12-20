<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\License;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Config\Services;
use InvalidArgumentException;
use Modules\License\Application\CreateTemplate;
use Modules\License\Application\DeactivateTemplate;
use Modules\License\Application\DTO\LicenseTemplateSummary;
use Modules\License\Application\Queries\LicenseOptionQuery;
use Modules\License\Application\UpdateTemplate;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;
use Modules\License\Domain\Entities\LicenseTemplate;
use Modules\License\Domain\Exceptions\TemplateNameTaken;
use Modules\License\Domain\Exceptions\TemplateNotFound;
use Modules\License\Domain\ValueObjects\UsageLimit;
use Tests\Support\TestCase;

/**
 * License template domain rules + use-case authorization/validation behavior
 * (LIC-001; PRD §6.7, §27.5 RBAC-REQ-03). Pure unit lane: in-memory
 * repository + spy audit writer; kernel authorizer/audit services are mocked.
 *
 * @covers LIC-001
 */
final class LicenseTemplateRulesTest extends TestCase
{
    private InMemoryTemplates $templates;
    private AuditSpy $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->templates = new InMemoryTemplates();
        $this->audit     = new AuditSpy();

        Services::resetSingle('auditWriter');
        Services::injectMock('auditWriter', $this->audit);
    }

    protected function tearDown(): void
    {
        Services::resetSingle('authorizer');
        Services::resetSingle('auditWriter');

        parent::tearDown();
    }

    // --------------------------------------------------------------------
    // Authorization at the use-case boundary (RBAC-REQ-03)
    // --------------------------------------------------------------------

    public function testGuestCannotCreateTemplate(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        (new CreateTemplate($this->templates))->handle(self::validInput());
    }

    public function testBuyerCannotCreateTemplate(): void
    {
        $this->actAs('buyer', [Permissions::CHECKOUT_EXECUTE]);

        $this->expectException(AuthorizationDeniedException::class);

        (new CreateTemplate($this->templates))->handle(self::validInput());
    }

    public function testBuyerCannotUpdateTemplate(): void
    {
        $id = $this->seedTemplate();
        $this->actAs('buyer', [Permissions::CHECKOUT_EXECUTE]);

        $this->expectException(AuthorizationDeniedException::class);

        (new UpdateTemplate($this->templates))->handle($id, self::validInput());
    }

    public function testBuyerCannotDeactivateTemplate(): void
    {
        $id = $this->seedTemplate();
        $this->actAs('buyer', [Permissions::CHECKOUT_EXECUTE]);

        $this->expectException(AuthorizationDeniedException::class);

        (new DeactivateTemplate($this->templates))->handle($id);
    }

    // --------------------------------------------------------------------
    // Create / update / deactivate behavior + audit
    // --------------------------------------------------------------------

    public function testAdminCreatePersistsTemplateAndAudits(): void
    {
        $this->actAs('admin', [Permissions::ADMIN_SETTINGS_MANAGE]);

        $id = (new CreateTemplate($this->templates))->handle(self::validInput());

        $template = $this->templates->findById($id);

        $this->assertNotNull($template);
        $this->assertSame('Automated test template', $template->name);
        $this->assertSame('automated-test-template', $template->slug);
        $this->assertTrue($template->isActive);
        $this->assertSame(5, $template->usageLimitByKind('desktop')?->limit);
        $this->assertNull($template->usageLimitByKind('webfont'));

        $this->assertSame(
            [['action' => 'license.template_created', 'targetType' => 'license_template', 'targetId' => $id]],
            $this->audit->entries,
        );
    }

    public function testCreateRejectsDuplicateName(): void
    {
        $this->actAs('admin', [Permissions::ADMIN_SETTINGS_MANAGE]);
        $this->seedTemplate();

        $this->expectException(TemplateNameTaken::class);

        (new CreateTemplate($this->templates))->handle(self::validInput());
    }

    public function testCreateRejectsDuplicateSlug(): void
    {
        $this->actAs('admin', [Permissions::ADMIN_SETTINGS_MANAGE]);
        $this->seedTemplate();

        $this->expectException(TemplateNameTaken::class);

        (new CreateTemplate($this->templates))->handle(
            self::validInput() + ['name' => 'Another name'],
        );
    }

    public function testUpdateMissingTemplateThrowsNotFound(): void
    {
        $this->actAs('admin', [Permissions::ADMIN_SETTINGS_MANAGE]);

        $this->expectException(TemplateNotFound::class);

        (new UpdateTemplate($this->templates))->handle(404, self::validInput());
    }

    public function testUpdateKeepsOwnIdentityAndAudits(): void
    {
        $id = $this->seedTemplate();
        $this->actAs('admin', [Permissions::ADMIN_SETTINGS_MANAGE]);

        (new UpdateTemplate($this->templates))->handle(
            $id,
            array_replace(self::validInput(), ['description' => 'Updated description']),
        );

        $template = $this->templates->findById($id);

        $this->assertSame('Updated description', $template?->description);
        $this->assertSame(
            'license.template_updated',
            $this->audit->entries[0]['action'],
        );
    }

    public function testUpdateClearsRemovedLimits(): void
    {
        $id = $this->seedTemplate();
        $this->actAs('admin', [Permissions::ADMIN_SETTINGS_MANAGE]);

        (new UpdateTemplate($this->templates))->handle(
            $id,
            array_replace(self::validInput(), ['usageLimits' => ['webfont' => 10]]),
        );

        $template = $this->templates->findById($id);

        $this->assertNull($template?->usageLimitByKind('desktop'));
        $this->assertSame(10, $template?->usageLimitByKind('webfont')?->limit);

        $row = $template?->toRow() ?? [];

        $this->assertNull($row['desktop_limit']);
        $this->assertSame(10, $row['webfont_limit']);
    }

    public function testDeactivateIsIdempotentAndAuditsOnce(): void
    {
        $id = $this->seedTemplate();
        $this->actAs('admin', [Permissions::ADMIN_SETTINGS_MANAGE]);

        (new DeactivateTemplate($this->templates))->handle($id);
        (new DeactivateTemplate($this->templates))->handle($id); // double submit

        $template = $this->templates->findById($id);

        $this->assertNotNull($template, 'Row is preserved — deactivation never deletes.');
        $this->assertFalse($template->isActive);
        $this->assertCount(1, $this->audit->entries);
        $this->assertSame('license.template_deactivated', $this->audit->entries[0]['action']);
    }

    public function testDeactivateUnknownTemplateThrowsNotFound(): void
    {
        $this->actAs('admin', [Permissions::ADMIN_SETTINGS_MANAGE]);

        $this->expectException(TemplateNotFound::class);

        (new DeactivateTemplate($this->templates))->handle(404);
    }

    // --------------------------------------------------------------------
    // Entity / value-object rules (PRD §6.7 usage-limit discipline)
    // --------------------------------------------------------------------

    public function testEmptyNameIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LicenseTemplate::draft('', 'slug', '', []);
    }

    public function testUnsafeSlugIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LicenseTemplate::draft('Name', 'not a slug!', '', []);
    }

    public function testDuplicateUsageLimitKindsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LicenseTemplate::draft('Name', 'slug', '', [
            self::limit('desktop', 1),
            self::limit('desktop', 2),
        ]);
    }

    public function testNegativeLimitIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        UsageLimit::fromKind('desktop', -1);
    }

    public function testLimitAboveUpperBoundIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        UsageLimit::fromKind('desktop', UsageLimit::LIMIT_MAX + 1);
    }

    public function testUnsetLimitMapsToNull(): void
    {
        $this->assertNull(UsageLimit::fromKind('desktop', null));

        $limit = UsageLimit::fromKind('desktop', 5);

        $this->assertSame('desktop_limit', $limit?->column());
        $this->assertSame(['kind' => 'desktop', 'limit' => 5], $limit?->toArray());
    }

    public function testUnknownLimitColumnIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        UsageLimit::fromColumnValue('seats_limit', 5);
    }

    // --------------------------------------------------------------------
    // DTO + query read seam
    // --------------------------------------------------------------------

    public function testSummaryFromRowCoercesValuesAndOmitsUnsetLimits(): void
    {
        $summary = LicenseTemplateSummary::fromRow([
            'id'            => '7',
            'name'          => 'Row template',
            'slug'          => 'row-template',
            'description'   => 'From a raw row',
            'is_active'     => '1',
            'desktop_limit' => '5',
            'webfont_limit' => null,
        ]);

        $this->assertSame(7, $summary->id);
        $this->assertTrue($summary->isActive);
        $this->assertSame(5, $summary->usageLimitByKind('desktop')?->limit);
        $this->assertNull($summary->usageLimitByKind('webfont'));

        $array = $summary->toArray();

        $this->assertSame(
            [['kind' => 'desktop', 'limit' => 5]],
            $array['usage_limits'],
            'Unset limits must be omitted, not zeroed (DEC-013).',
        );
    }

    public function testListActiveReturnsOnlyActiveSummaries(): void
    {
        $activeId = $this->seedTemplate();
        $inactiveId = $this->seedTemplate(name: 'Inactive template', slug: 'inactive-template', isActive: false);

        $query = new LicenseOptionQuery($this->templates);
        $active = $query->listActive();

        $this->assertCount(1, $active);
        $this->assertSame($activeId, $active[0]->id);
        $this->assertTrue($active[0]->isActive);

        $this->assertNull($query->find(404));
        $this->assertSame($activeId, $query->find($activeId)?->id);
    }

    /**
     * ERN-4 seam contract: findMany() resolves the whole id set in ONE call,
     * keyed by template id; absent ids are omitted; the inactive template
     * still resolves (no activity filter on the detail path, mirroring
     * find()); an empty id list resolves to an empty map.
     */
    public function testFindManyResolvesTheWholeIdSetKeyedById(): void
    {
        $activeId   = $this->seedTemplate();
        $inactiveId = $this->seedTemplate(name: 'Inactive template', slug: 'inactive-template', isActive: false);

        $query  = new LicenseOptionQuery($this->templates);
        $result = $query->findMany([$activeId, $inactiveId, 404, $activeId]);

        $this->assertSame(
            [$activeId, $inactiveId],
            array_keys($result),
            'Keyed by template id; the absent id 404 is omitted; duplicate ids collapse.',
        );
        $this->assertTrue($result[$activeId]->isActive);
        $this->assertFalse($result[$inactiveId]->isActive, 'findMany carries no activity filter (parity with find()).');
        $this->assertSame([], $query->findMany([]));
    }

    // --------------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------------

    private function actAs(string $group, array $permissions): void
    {
        Services::resetSingle('authorizer');
        Services::injectMock(
            'authorizer',
            Authorizer::forActor(
                new ActorContext(
                    $group === 'admin' ? 1 : 2,
                    $group . '@example.test',
                    [$group],
                    $permissions,
                    'req_test',
                ),
            ),
        );
    }

    private function seedTemplate(
        string $name = 'Automated test template',
        string $slug = 'automated-test-template',
        bool $isActive = true,
    ): int {
        return $this->templates->insert(
            LicenseTemplate::draft(
                $name,
                $slug,
                'Seeded fixture template',
                [self::limit('desktop', 5)],
                $isActive,
            ),
        );
    }

    private static function limit(string $kind, int $value): UsageLimit
    {
        return UsageLimit::fromKind($kind, $value)
            ?? throw new \LogicException('Expected a non-null usage limit.');
    }

    /**
     * @return array{name: string, slug: string, description: string, usageLimits: array<string, int|null>}
     */
    private static function validInput(): array
    {
        return [
            'name'        => 'Automated test template',
            'slug'        => 'automated-test-template',
            'description' => 'Fixture',
            'usageLimits' => ['desktop' => 5, 'webfont' => null],
        ];
    }
}

/**
 * In-memory repository stand-in (unit lane — no DB, ARCHITECTURE.md §9).
 */
final class InMemoryTemplates implements LicenseTemplateRepositoryInterface
{
    /** @var array<int, LicenseTemplate> */
    private array $rows = [];

    private int $nextId = 1;

    public function list(PageRequest $pageRequest, bool $includeInactive = false): PageResult
    {
        $items = array_values(array_filter(
            $this->rows,
            static fn (LicenseTemplate $template): bool => $includeInactive || $template->isActive,
        ));

        return new PageResult($items, $pageRequest->page, $pageRequest->perPage, count($items));
    }

    public function listActive(): array
    {
        return array_values(array_filter(
            $this->rows,
            static fn (LicenseTemplate $template): bool => $template->isActive,
        ));
    }

    public function findById(int $id): ?LicenseTemplate
    {
        return $this->rows[$id] ?? null;
    }

    public function findMany(array $ids): array
    {
        $found = [];

        foreach ($ids as $id) {
            if (isset($this->rows[$id])) {
                $found[$id] = $this->rows[$id];
            }
        }

        return array_values($found);
    }

    public function findByName(string $name): ?LicenseTemplate
    {
        foreach ($this->rows as $template) {
            if ($template->name === $name) {
                return $template;
            }
        }

        return null;
    }

    public function findBySlug(string $slug): ?LicenseTemplate
    {
        foreach ($this->rows as $template) {
            if ($template->slug === $slug) {
                return $template;
            }
        }

        return null;
    }

    public function nameExists(string $name, ?int $ignoreId = null): bool
    {
        foreach ($this->rows as $id => $template) {
            if ($template->name === $name && $id !== $ignoreId) {
                return true;
            }
        }

        return false;
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        foreach ($this->rows as $id => $template) {
            if ($template->slug === $slug && $id !== $ignoreId) {
                return true;
            }
        }

        return false;
    }

    public function insert(LicenseTemplate $template): int
    {
        $id = $this->nextId++;

        $this->rows[$id] = LicenseTemplate::fromRow(
            ['id' => $id] + $template->toRow(),
        );

        return $id;
    }

    public function update(LicenseTemplate $template): void
    {
        $id = $template->id ?? throw new InvalidArgumentException('Missing id.');

        $this->rows[$id] = $template;
    }
}

/**
 * Audit spy (records entries for assertions; also exercises the
 * Common\Contracts\AuditWriterInterface signature).
 */
final class AuditSpy implements AuditWriterInterface
{
    /** @var list<array{action: string, targetType: string, targetId: int|string|null}> */
    public array $entries = [];

    public function record(
        string $action,
        string $targetType,
        int|string|null $targetId,
        array $context = [],
    ): void {
        $this->entries[] = [
            'action'     => $action,
            'targetType' => $targetType,
            'targetId'   => $targetId,
        ];
    }
}
