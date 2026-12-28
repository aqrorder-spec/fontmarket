<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\License;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Config\Services;
use Modules\License\Application\CreateTemplate;
use Modules\License\Application\UpdateTemplate;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;
use Modules\License\Domain\Entities\LicenseTemplate;
use Modules\License\Domain\Exceptions\TemplateNameTaken;
use Tests\Support\TestCase;

/**
 * PM2-LIC-03 remediation lane (PM-AUD-02 finding, 2026-12-28): the
 * template CRUD's name/slug guards are check-then-insert/update — a
 * racing duplicate create/update (both anchors carry DB UNIQUEs) dies
 * RAW on the constraint instead of the typed TemplateNameTaken the
 * surface promises. Admin-only (ADMIN_SETTINGS_MANAGE), fail-closed,
 * single-actor class — but the raw death is still the finding.
 *
 * This lane stages the losing writer's interleaving through the stale
 * read window (the house racing-double pattern): the pre-check reads
 * STALE false while the UNIQUE is about to fire; the insert/update then
 * dies with BOTH CI4 failure shapes — the driver-shaped
 * DatabaseException (transException/test posture) and the silent
 * posture (the create arm's insertID-0 / the update arm's failure
 * guard). The command must TRANSLATE every raced duplicate into the
 * typed TemplateNameTaken (classify → verify-by-re-read), never
 * propagate a raw constraint death.
 *
 * RED against the 2026-12-28 baseline: the raw DatabaseException /
 * silent zero-id / raw guard RuntimeException propagate out of
 * handle() — that failure IS the finding.
 *
 * @covers PM2-LIC-03
 */
final class TemplateDuplicateTranslationTest extends TestCase
{
    private TemplateRaceAuditSpy $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->audit = new TemplateRaceAuditSpy();

        Services::resetSingle('auditWriter');
        Services::injectMock('auditWriter', $this->audit);

        $this->actAsAdmin();
    }

    protected function tearDown(): void
    {
        Services::resetSingle('authorizer');
        Services::resetSingle('auditWriter');

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // Create: the losing writer's interleaving (both CI4 shapes)
    // ----------------------------------------------------------------

    public function testRacedCreateDuplicateNameSurfacesTheTypedFailure(): void
    {
        $templates = new RacingTemplates();
        $templates->throwOnInsert = 'SQLite UNIQUE constraint failed: license_templates.name';

        $this->expectException(TemplateNameTaken::class);

        (new CreateTemplate($templates))->handle(self::createInput());
    }

    public function testRacedCreateSilentInsertSurfacesTheTypedFailure(): void
    {
        $templates = new RacingTemplates();
        $templates->silentInsertZero = true;

        $this->expectException(TemplateNameTaken::class);

        (new CreateTemplate($templates))->handle(self::createInput());
    }

    // ----------------------------------------------------------------
    // Update: the same translation on both anchors
    // ----------------------------------------------------------------

    public function testRacedUpdateDuplicateSlugSurfacesTheTypedFailure(): void
    {
        $templates = new RacingTemplates();
        $templates->seededId = $templates->insert(self::draft());

        $this->expectException(TemplateNameTaken::class);

        $templates->throwOnUpdate = 'SQLite UNIQUE constraint failed: license_templates.slug';

        (new UpdateTemplate($templates))->handle($templates->seededId(), self::updateInput());
    }

    public function testRacedUpdateSilentGuardSurfacesTheTypedFailure(): void
    {
        $templates = new RacingTemplates();
        $templates->seededId = $templates->insert(self::draft());

        $this->expectException(TemplateNameTaken::class);

        $templates->silentUpdateGuard = 'license_templates update failed; the typed surface, not the raw guard.';

        (new UpdateTemplate($templates))->handle($templates->seededId(), self::updateInput());
    }

    // ----------------------------------------------------------------
    // Fail-closed control arm (correct on BOTH old and new code)
    // ----------------------------------------------------------------

    public function testNonDuplicateCreateFailuresStillPropagateUnchanged(): void
    {
        $templates = new RacingTemplates();
        $templates->throwOnInsert = 'SQLite FOREIGN KEY constraint failed';

        $this->expectException(DatabaseException::class);

        (new CreateTemplate($templates))->handle(self::createInput());
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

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
                    'req_template_race',
                ),
            ),
        );
    }

    private static function draft(): LicenseTemplate
    {
        return LicenseTemplate::draft(
            'Raced Template',
            'raced-template',
            'Fixture',
            [],
            true,
        );
    }

    /**
     * @return array{name: string, slug: string, description: string, usageLimits: array<string, int|null>}
     */
    private static function createInput(): array
    {
        return [
            'name'        => 'Raced Template',
            'slug'        => 'raced-template',
            'description' => 'Fixture',
            'usageLimits' => [],
        ];
    }

    /**
     * @return array{name: string, slug: string, description: string, usageLimits: array<string, int|null>}
     */
    private static function updateInput(): array
    {
        return [
            'name'        => 'Raced Template Renamed',
            'slug'        => 'taken-slug',
            'description' => 'Fixture',
            'usageLimits' => [],
        ];
    }
}

/**
 * Stale-read racing double (test infrastructure only): the FIRST
 * nameExists/slugExists call answers STALE false (the loser's race
 * window); the first insert/update fires the scripted failure shape
 * (driver-shaped DatabaseException, silent insertID-0, or the silent
 * update guard); every later read is truthful. The interface contract
 * itself (insert(): int, update(): void) is UNCHANGED by this batch —
 * the double survives the GREEN half untouched.
 */
final class RacingTemplates implements LicenseTemplateRepositoryInterface
{
    public ?int $seededId = null;

    private bool $nameStaleWindow = true;

    private bool $slugStaleWindow = true;

    private bool $insertArmed = true;

    private bool $updateArmed = true;

    public ?string $throwOnInsert = null;

    public bool $silentInsertZero = false;

    public ?string $throwOnUpdate = null;

    public ?string $silentUpdateGuard = null;

    public function seededId(): int
    {
        return $this->seededId ?? throw new \LogicException('No template seeded.');
    }

    public function list(PageRequest $pageRequest, bool $includeInactive = false): PageResult
    {
        return new PageResult([], $pageRequest->page, $pageRequest->perPage, 0);
    }

    public function listActive(): array
    {
        return [];
    }

    public function findById(int $id): ?LicenseTemplate
    {
        if ($id !== $this->seededId) {
            return null;
        }

        // The seeded row, constructed IN the double's own scope (the
        // 530febb lesson: self:: in a double resolves to the DOUBLE, never
        // the test class — an undefined-method Error is a test bug, not a
        // RED reason).
        return LicenseTemplate::fromRow(
            ['id' => $id] + LicenseTemplate::draft(
                'Raced Template',
                'raced-template',
                'Fixture',
                [],
                true,
            )->toRow(),
        );
    }

    public function findMany(array $ids): array
    {
        return [];
    }

    public function findByName(string $name): ?LicenseTemplate
    {
        return null;
    }

    public function findBySlug(string $slug): ?LicenseTemplate
    {
        return null;
    }

    public function nameExists(string $name, ?int $ignoreId = null): bool
    {
        if ($this->nameStaleWindow) {
            // The losing writer's race window: the UNIQUE is about to
            // fire, but this pre-check still answers the pre-race false.
            $this->nameStaleWindow = false;

            return false;
        }

        return $this->nameIsTaken($name);
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        if ($this->slugStaleWindow) {
            $this->slugStaleWindow = false;

            return false;
        }

        // The truthful post-race read: the racing winner committed the
        // anchor ('taken-slug' for the update lanes, 'raced-template'
        // for the create lanes).
        return in_array($slug, ['raced-template', 'taken-slug'], true) && $slug !== '';
    }

    public function insert(LicenseTemplate $template): int
    {
        if ($this->insertArmed) {
            $this->insertArmed = false;

            if ($this->throwOnInsert !== null) {
                throw new DatabaseException($this->throwOnInsert);
            }

            if ($this->silentInsertZero) {
                return 0;
            }
        }

        return 1;
    }

    public function update(LicenseTemplate $template): void
    {
        if ($this->updateArmed) {
            $this->updateArmed = false;

            if ($this->throwOnUpdate !== null) {
                throw new DatabaseException($this->throwOnUpdate);
            }

            if ($this->silentUpdateGuard !== null) {
                throw new \RuntimeException($this->silentUpdateGuard);
            }
        }
    }

    private function nameIsTaken(string $name): bool
    {
        // The truthful post-race read: the racing winner committed the
        // ORIGINAL name — the update lane's RENAMED name is free (its
        // collision is on the slug).
        return $name === 'Raced Template';
    }
}

/**
 * Audit spy (records entries for assertions; also exercises the
 * Common\Contracts\AuditWriterInterface signature) — file-local, named
 * uniquely to avoid the LicenseTemplateRulesTest lane's own spy.
 */
final class TemplateRaceAuditSpy implements AuditWriterInterface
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
