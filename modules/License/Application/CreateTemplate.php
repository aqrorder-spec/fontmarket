<?php

declare(strict_types=1);

namespace Modules\License\Application;

use Common\Authorization\Permissions;
use Common\Persistence\UniqueKeyViolation;
use Common\Tx\AtomicTransaction;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;
use Modules\License\Domain\Entities\LicenseTemplate;
use Modules\License\Domain\Exceptions\TemplateNameTaken;
use Modules\License\Domain\ValueObjects\UsageLimit;

/**
 * Create a platform-approved license template (LIC-001).
 *
 * Authorization at the use-case boundary (PRD §27.5 rule 5; RBAC-REQ-03),
 * persistence through the repository contract, audit through the shared
 * AuditWriter seam (ADR-0012).
 *
 * PM2-LIC-03 (2026-12-28): the name/slug pre-checks are belt, not fence —
 * the DB UNIQUEs are the fence — so the racing duplicate (the pre-check
 * answered pre-race while another writer commits the anchor) is
 * TRANSLATED into the typed TemplateNameTaken: both CI4 failure shapes
 * (the thrown DatabaseException classified through UniqueKeyViolation,
 * and the silent insertID-0), each VERIFIED by the anchor re-read before
 * answering typed (the classifier's verify-after-catch rule — an
 * unverified signal rethrows).
 *
 * @covers LIC-001
 */
final class CreateTemplate
{
    public function __construct(private readonly LicenseTemplateRepositoryInterface $templates)
    {
    }

    /**
     * @param array{
     *     name: string,
     *     slug: string,
     *     description?: string,
     *     is_active?: bool,
     *     usageLimits?: array<string, int|null>
     * } $input keyed by usage-limit kind; null/absent kind = limit not set
     *     (TBD semantics, PRD §6.7 + DEC-013).
     *
     * @throws \Common\Authorization\AuthorizationDeniedException
     * @throws \InvalidArgumentException                  invalid name/slug/limits
     * @throws TemplateNameTaken                           name or slug duplicate
     *
     * @return int created template id
     */
    public function handle(array $input): int
    {
        // permission binding decision: ADMIN_SETTINGS_MANAGE (no dedicated license key in matrix)
        service('authorizer')->requirePermission(Permissions::ADMIN_SETTINGS_MANAGE);

        $template = LicenseTemplate::draft(
            name: (string) ($input['name'] ?? ''),
            slug: (string) ($input['slug'] ?? ''),
            description: (string) ($input['description'] ?? ''),
            usageLimits: self::normalizeLimits($input['usageLimits'] ?? []),
            isActive: filter_var($input['is_active'] ?? true, FILTER_VALIDATE_BOOL),
        );

        if ($this->templates->nameExists($template->name)) {
            throw TemplateNameTaken::forName($template->name);
        }

        if ($this->templates->slugExists($template->slug)) {
            throw TemplateNameTaken::forSlug($template->slug);
        }

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-01): the insert and its audit row
        // share ONE AtomicTransaction boundary — a failing audit write
        // rolls the template row back (before the fix the row committed
        // FIRST and the audit row appended after: an audit failure left a
        // committed, unaudited privileged mutation).
        return AtomicTransaction::run(
            'license.create_template#' . $template->slug,
            function () use ($template): int {
                // PM2-LIC-03: the raced duplicate translation — both CI4 shapes.
                try {
                    $id = $this->templates->insert($template);
                } catch (DatabaseException $collision) {
                    throw $this->translateRacedAnchor($collision, $template);
                }

                if ($id <= 0) {
                    // The default production/child posture: the insert failed
                    // SILENTLY (insertID 0). The anchor re-read is the only
                    // discriminator — a taken anchor answers typed, anything else
                    // fails loudly (never a silent success).
                    $this->assertAnchorsStillFree($template);

                    throw new \RuntimeException('license_templates insert failed; no typed anchor matched.');
                }

                service('auditWriter')->record(
                    'license.template_created',
                    'license_template',
                    $id,
                    ['name' => $template->name, 'slug' => $template->slug],
                );

                return $id;
            },
        );
    }

    /**
     * PM2-LIC-03: the racing duplicate's translation — classify the
     * constraint death on license_templates' UNIQUE anchors, VERIFY by
     * the anchor re-read, and answer the typed failure; every other
     * shape (and every unverified signal) rethrows unchanged (fail-closed).
     */
    private function translateRacedAnchor(DatabaseException $collision, LicenseTemplate $template): DatabaseException
    {
        if (UniqueKeyViolation::onTable($collision, 'license_templates')) {
            $this->assertAnchorsStillFree($template);
        }

        return $collision;
    }

    /**
     * The anchor re-read AFTER the catch: a taken anchor answers the typed
     * TemplateNameTaken (the graceful surface this command promises); a
     * free anchor is an unverified signal — the caller rethrows.
     */
    private function assertAnchorsStillFree(LicenseTemplate $template): void
    {
        if ($this->templates->nameExists($template->name)) {
            throw TemplateNameTaken::forName($template->name);
        }

        if ($this->templates->slugExists($template->slug)) {
            throw TemplateNameTaken::forSlug($template->slug);
        }
    }

    /**
     * Map raw kind => value input to VOs; empty/absent values drop out as
     * unset limits.
     *
     * @param array<string, int|string|null> $limits
     *
     * @return list<UsageLimit>
     */
    private static function normalizeLimits(array $limits): array
    {
        $normalized = [];

        foreach ($limits as $kind => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            $normalized[] = UsageLimit::fromKind((string) $kind, (int) $value);
        }

        return $normalized;
    }
}
