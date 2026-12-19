<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\License;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\License\Database\Migrations\CreateLicenseTemplates;
use Modules\License\Domain\Entities\LicenseTemplate;
use Modules\License\Domain\ValueObjects\UsageLimit;
use Modules\License\Infrastructure\DatabaseProvider;
use Tests\Support\TestCase;

/**
 * license_templates migration + repository round-trip on the SQLite test
 * connection (LIC-001; integration lane per CONVENTIONS.md).
 *
 * The migration class is executed directly (instantiating it uses the
 * configured default group — 'tests' under the testing environment), which
 * keeps this test independent of module-migration discovery wiring.
 *
 * @covers LIC-001
 */
final class LicenseTemplatesMigrationTest extends TestCase
{
    private ?CreateLicenseTemplates $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = new CreateLicenseTemplates();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('license_templates')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        // Rows only (Tests\Support\Table::truncateMaster()) — dropping the
        // tables here stranded every later lane (missing-table cascades).
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testTableIsCreatedWithExpectedColumns(): void
    {
        $this->assertTrue(\Tests\Support\Table::exists('license_templates'));

        $columns = array_column(db()->getFieldData('license_templates'), 'name');

        $expected = [
            'id',
            'name',
            'slug',
            'description',
            'desktop_limit',
            'webfont_limit',
            'app_limit',
            'epub_limit',
            'server_limit',
            'broadcast_limit',
            'is_active',
            'created_at',
            'updated_at',
        ];

        $this->assertEqualsCanonicalizing($expected, $columns);
    }

    public function testNameAndSlugAreUnique(): void
    {
        db()->table('license_templates')->insert([
            'name'       => 'Unique template',
            'slug'       => 'unique-template',
            'is_active'  => 1,
        ]);

        $duplicateName = false;

        try {
            db()->table('license_templates')->insert([
                'name'      => 'Unique template',
                'slug'      => 'another-slug',
                'is_active' => 1,
            ]);
        } catch (DatabaseException) {
            $duplicateName = true;
        }

        $this->assertTrue($duplicateName, 'Duplicate name must be rejected by the unique constraint.');

        $duplicateSlug = false;

        try {
            db()->table('license_templates')->insert([
                'name'      => 'Different name',
                'slug'      => 'unique-template',
                'is_active' => 1,
            ]);
        } catch (DatabaseException) {
            $duplicateSlug = true;
        }

        $this->assertTrue($duplicateSlug, 'Duplicate slug must be rejected by the unique constraint.');
    }

    public function testNewTemplateIsActiveByDefault(): void
    {
        db()->table('license_templates')->insert([
            'name' => 'Default flag template',
            'slug' => 'default-flag-template',
        ]);

        $row = db()->table('license_templates')
            ->where('slug', 'default-flag-template')
            ->get()
            ->getRowArray();

        $this->assertSame('1', (string) $row['is_active']);
    }

    public function testRepositoryRoundTripInsertReadUpdate(): void
    {
        $repository = DatabaseProvider::licenseTemplateRepository();

        $id = $repository->insert(
            LicenseTemplate::draft(
                'Round-trip template',
                'round-trip-template',
                'Integration fixture',
                [
                    UsageLimit::fromKind('desktop', 3),
                    UsageLimit::fromKind('webfont', 10),
                ],
            ),
        );

        $template = $repository->findById($id);

        $this->assertNotNull($template);
        $this->assertSame('Round-trip template', $template->name);
        $this->assertTrue($template->isActive);
        $this->assertSame(3, $template->usageLimitByKind('desktop')?->limit);
        $this->assertSame(10, $template->usageLimitByKind('webfont')?->limit);
        $this->assertNull($template->usageLimitByKind('broadcast'));
        $this->assertNotNull($template->createdAt, 'useTimestamps must populate created_at.');

        $repository->update(
            $template->withDetails(
                'Round-trip template v2',
                'round-trip-template',
                'Updated description',
                [UsageLimit::fromKind('desktop', 5)],
            ),
        );

        $updated = $repository->findById($id);

        $this->assertSame('Round-trip template v2', $updated?->name);
        $this->assertSame(5, $updated?->usageLimitByKind('desktop')?->limit);
        $this->assertNull($updated?->usageLimitByKind('webfont'), 'Cleared limit must persist as NULL.');
    }

    public function testDeactivatedTemplateIsPreservedAndHiddenFromActiveList(): void
    {
        $repository = DatabaseProvider::licenseTemplateRepository();

        $activeId = $repository->insert(
            LicenseTemplate::draft('Stays active', 'stays-active', 'fixture', []),
        );
        $inactiveId = $repository->insert(
            LicenseTemplate::draft('To be deactivated', 'to-be-deactivated', 'fixture', []),
        );

        $inactive = $repository->findById($inactiveId);
        $repository->update($inactive->deactivate());

        $activeIds = array_map(
            static fn (LicenseTemplate $template): int => (int) $template->id,
            $repository->listActive(),
        );

        $this->assertContains($activeId, $activeIds);
        $this->assertNotContains($inactiveId, $activeIds);
        $this->assertNotNull($repository->findById($inactiveId), 'Rows are never deleted (records preserved).');
    }
}
