<?php

declare(strict_types=1);

namespace Tests\Architecture;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Common\Authorization\AuthorizationDeniedException;
use Tests\Support\TestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the admin gate as a LANE.
 *
 * (a) BEHAVIORAL — every /admin POST route the router registers, self-
 *     enrolling: a guest is pushed to login; a logged-in buyer gets NO
 *     exception (or only the harness-rethrown 403-carrying denial — what
 *     production renders as 403), never a 2xx mutation, and audit_logs
 *     stays unchanged. A new admin route joins the lane by itself.
 * (b) LEXICAL — the ROUTE => gate/command table: the gate file speaks
 *     the permission vocabulary and the audited command records its row.
 *     The three commands whose gate MOVES INTO the command (ProcessPayout,
 *     SettingsService::update, TemplateCrud) name the COMMAND as the gate
 *     file — a bare actorId never carried the groups the gate needs.
 *
 * @covers PM5-ADM-04
 */
final class AdminMutationGateTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    // ----------------------------------------------------------------
    // (a) BEHAVIORAL — every admin POST route refuses a buyer
    // ----------------------------------------------------------------

    public function testEveryAdminPostRouteRefusesABuyerAndWritesNoAuditRow(): void
    {
        $adminRoutes = $this->adminPostRoutes();

        self::assertNotEmpty($adminRoutes, 'the lane must enumerate admin POST routes');

        $buyer = $this->stageBuyer();

        $concretes = [];

        foreach (array_keys($adminRoutes) as $pattern) {
            $concretes[] = $this->concretize($pattern);
        }

        // ----------------------------------------------------------------
        // PASS 1 — GUEST: the session filter pushes every admin POST to
        // the login entry. (All guest probes run BEFORE any login: a guest
        // probe after a buyer probe would ride the logged-in session.)
        // ----------------------------------------------------------------
        foreach ($concretes as $concrete) {
            $guest = $this->post($concrete, $this->withCsrf([]));

            $guestStatus = $guest->response()->getStatusCode();

            self::assertSame(
                302,
                $guestStatus,
                sprintf('a guest on %s is pushed to the login entry (observed %d).', $concrete, $guestStatus),
            );
            self::assertStringContainsString('login', (string) $guest->getRedirectUrl(), 'the guest redirect targets the login entry.');
        }

        // ----------------------------------------------------------------
        // PASS 2 — BUYER: refused, nothing written, no unexpected exception.
        // ----------------------------------------------------------------
        $this->loginShieldUser($buyer);

        $exposed = [];

        foreach ($concretes as $concrete) {
            $before = db()->table('audit_logs')->countAllResults();

            try {
                $result = $this->post($concrete, $this->withCsrf([]));

                $status = $result->response()->getStatusCode();

                if (! in_array($status, [302, 403, 404], true)) {
                    $exposed[] = sprintf('%s → HTTP %d', $concrete, $status);

                    continue;
                }
            } catch (AuthorizationDeniedException $denied) {
                // The harness rethrows what production renders: the accepted
                // outcome is the 403-carrying denial — what production
                // renders as 403, never anything else.
                if (! $denied instanceof \CodeIgniter\Exceptions\HTTPExceptionInterface
                    || $denied->getCode() !== 403) {
                    $exposed[] = sprintf('%s → denial without 403 semantics (code %d)', $concrete, $denied->getCode());

                    continue;
                }
            } catch (\Throwable $crash) {
                $exposed[] = sprintf('%s → %s: %s', $concrete, $crash::class, mb_substr($crash->getMessage(), 0, 160));

                continue;
            }

            $after = db()->table('audit_logs')->countAllResults();

            self::assertSame(
                $before,
                $after,
                sprintf('PM5-ADM-04: the buyer POST on %s writes NO audit row.', $concrete),
            );
        }

        self::assertSame(
            [],
            $exposed,
            "PM5-ADM-04: every admin POST route refuses a buyer — the exposures observed verbatim:\n" . implode("\n", $exposed),
        );
    }

    // ----------------------------------------------------------------
    // (b) LEXICAL — the gate file + the audited command per route
    // ----------------------------------------------------------------

    /**
     * @dataProvider provideMutations
     */
    public function testTheGateFileSpeaksThePermissionVocabularyAndTheCommandRecords(
        string $routePattern,
        string $gateFile,
        string $commandFile,
    ): void {
        $gatePath    = ROOTPATH . $gateFile;
        $commandPath = ROOTPATH . $commandFile;

        self::assertFileExists($gatePath, 'the gate file exists: ' . $gateFile);
        self::assertFileExists($commandPath, 'the audited command exists: ' . $commandFile);

        $gateSource = (string) file_get_contents($gatePath);

        self::assertTrue(
            str_contains($gateSource, 'requirePermission(') || str_contains($gateSource, '->can('),
            sprintf('PM5-ADM-04: the gate for %s speaks the permission vocabulary (requirePermission/can) in %s.', $routePattern, $gateFile),
        );

        $commandSource = (string) file_get_contents($commandPath);

        self::assertStringContainsString(
            '->record(',
            $commandSource,
            sprintf('PM5-ADM-04: the mutation behind %s is audit-recorded in %s.', $routePattern, $commandFile),
        );
    }

    /**
     * The ROUTE => gate/command table. The three entries whose gate MOVES
     * INTO the command (PM5-ADM-04) name the command file as the gate.
     *
     * @return list<list<string>>
     */
    public static function provideMutations(): array
    {
        return [
            ['admin/creators/applications/([0-9]+)/decision', 'modules/Creator/Presentation/AdminDecisionsController.php', 'modules/Creator/Application/DecideApplication.php'],
            ['admin/licenses/store', 'modules/License/Presentation/AdminTemplatesController.php', 'modules/License/Application/CreateTemplate.php'],
            ['admin/licenses/([0-9]+)/update', 'modules/License/Presentation/AdminTemplatesController.php', 'modules/License/Application/UpdateTemplate.php'],
            ['admin/licenses/([0-9]+)/deactivate', 'modules/License/Presentation/AdminTemplatesController.php', 'modules/License/Application/DeactivateTemplate.php'],
            ['admin/moderation/products/([0-9]+)/pickup', 'modules/Catalog/Presentation/AdminModerationController.php', 'modules/Catalog/Application/Commands/PickUpProductForReview.php'],
            ['admin/moderation/products/([0-9]+)/approve', 'modules/Catalog/Presentation/AdminModerationController.php', 'modules/Catalog/Application/Commands/DecideProduct.php'],
            ['admin/moderation/products/([0-9]+)/reject', 'modules/Catalog/Presentation/AdminModerationController.php', 'modules/Catalog/Application/Commands/DecideProduct.php'],
            ['admin/moderation/products/([0-9]+)/request-changes', 'modules/Catalog/Presentation/AdminModerationController.php', 'modules/Catalog/Application/Commands/DecideProduct.php'],
            ['admin/moderation/products/([0-9]+)/suspend', 'modules/Catalog/Presentation/AdminModerationController.php', 'modules/Catalog/Application/Commands/SuspendProduct.php'],
            ['admin/moderation/products/([0-9]+)/resolve', 'modules/Catalog/Presentation/AdminModerationController.php', 'modules/Catalog/Application/Commands/ResolveSuspension.php'],
            ['admin/catalog/taxonomy/categories', 'modules/Catalog/Presentation/AdminTaxonomyController.php', 'modules/Catalog/Application/Commands/CreateTaxonomyValue.php'],
            ['admin/catalog/taxonomy/categories/([0-9]+)', 'modules/Catalog/Presentation/AdminTaxonomyController.php', 'modules/Catalog/Application/Commands/UpdateTaxonomyValue.php'],
            ['admin/catalog/taxonomy/tags', 'modules/Catalog/Presentation/AdminTaxonomyController.php', 'modules/Catalog/Application/Commands/CreateTaxonomyValue.php'],
            ['admin/catalog/taxonomy/tags/([0-9]+)', 'modules/Catalog/Presentation/AdminTaxonomyController.php', 'modules/Catalog/Application/Commands/UpdateTaxonomyValue.php'],
            ['admin/catalog/collections', 'modules/Catalog/Presentation/AdminCollectionsController.php', 'modules/Catalog/Application/Commands/CreateCollection.php'],
            ['admin/catalog/collections/([0-9]+)', 'modules/Catalog/Presentation/AdminCollectionsController.php', 'modules/Catalog/Application/Commands/UpdateCollection.php'],
            ['admin/catalog/collections/([0-9]+)/delete', 'modules/Catalog/Presentation/AdminCollectionsController.php', 'modules/Catalog/Application/Commands/DeleteCollection.php'],
            ['admin/catalog/collections/([0-9]+)/products', 'modules/Catalog/Presentation/AdminCollectionsController.php', 'modules/Catalog/Application/Commands/AttachProductToCollection.php'],
            ['admin/catalog/collections/([0-9]+)/products/([0-9]+)/remove', 'modules/Catalog/Presentation/AdminCollectionsController.php', 'modules/Catalog/Application/Commands/DetachProductFromCollection.php'],
            ['admin/finance/payouts/([0-9]+)/approve', 'modules/Finance/Presentation/Admin/FinanceController.php', 'modules/Finance/Application/Commands/ApprovePayout.php'],
            ['admin/finance/payouts/([0-9]+)/process', 'modules/Finance/Application/Commands/ProcessPayout.php', 'modules/Finance/Application/Commands/ProcessPayout.php'],
            ['admin/notifications/templates', 'modules/Notification/Application/Commands/TemplateCrud.php', 'modules/Notification/Application/Commands/TemplateCrud.php'],
            ['admin/promotions/coupons', 'modules/Promotion/Presentation/AdminCouponsController.php', 'modules/Promotion/Application/Commands/CreateCoupon.php'],
            ['admin/promotions/coupons/([0-9]+)', 'modules/Promotion/Presentation/AdminCouponsController.php', 'modules/Promotion/Application/Commands/UpdateCoupon.php'],
            ['admin/promotions/coupons/([0-9]+)/activate', 'modules/Promotion/Presentation/AdminCouponsController.php', 'modules/Promotion/Application/Commands/SetCouponActive.php'],
            ['admin/promotions/coupons/([0-9]+)/deactivate', 'modules/Promotion/Presentation/AdminCouponsController.php', 'modules/Promotion/Application/Commands/SetCouponActive.php'],
            ['admin/reviews/([0-9]+)/moderate', 'modules/Engagement/Presentation/AdminReviewModerationController.php', 'modules/Engagement/Application/Commands/ModerateReview.php'],
            ['admin/reviews/([0-9]+)/reports', 'modules/Engagement/Presentation/AdminReviewModerationController.php', 'modules/Engagement/Application/Commands/ModerateReviewReport.php'],
            ['admin/settings', 'modules/Settings/Application/SettingsService.php', 'modules/Settings/Application/SettingsService.php'],
        ];
    }

    // ----------------------------------------------------------------
    // Route table plumbing
    // ----------------------------------------------------------------

    /**
     * Every registered admin POST route, keyed by the router's pattern.
     *
     * @return array<string, string>
     */
    private function adminPostRoutes(): array
    {
        $all = service('routes')->getRoutes('POST');

        $admin = [];

        foreach ($all as $pattern => $handler) {
            if (str_starts_with((string) $pattern, 'admin')) {
                $admin[(string) $pattern] = (string) $handler;
            }
        }

        return $admin;
    }

    /**
     * Replace the router's regex placeholders with concrete values so the
     * pattern can be POSTed.
     */
    private function concretize(string $pattern): string
    {
        return str_replace(['([0-9]+)', '(:segment)', '(:any)'], ['1', 'x', 'y'], $pattern);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }

    private function stageBuyer(): \CodeIgniter\Shield\Entities\User
    {
        helper('auth');

        $users  = model(\CodeIgniter\Shield\Models\UserModel::class);
        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'admin_gate_buyer_' . $suffix,
            'email'    => 'admin_gate_buyer_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup('buyer');

        return $user;
    }
}
