<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Settings;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\TestCase;

/**
 * HTTP behavior of the operating-mode admin surface (D28-MOM-SURFACE-01
 * — the register's own D28 remainder): the page sits behind the session
 * filter and the ADMIN_SETTINGS_MANAGE read gate; the request/approve/
 * execute/cancel actions drive the REAL MOM commands (each with its own
 * authoritative permission — maker-checker: request ≠ approve) and the
 * typed machine refusals (no-op target, an existing open transition,
 * maker-checker violation) surface as flash errors, never 500s.
 *
 * The marketplace configuration is the process-wide shared seeded v1
 * (MULTI_VENDOR) — every lane restores that baseline in tearDown (the
 * ModeTransitionIntegrationTest posture).
 *
 * Shield API usage follows the documented 1.2 public API
 * (NEEDS_REVIEW at the owner install gate per ADR-0014 — the
 * SettingsAccessTest precedent).
 *
 * @covers \Modules\Settings\Presentation\Admin\AdminOperatingModeController
 */
final class OperatingModeAdminSurfaceTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();

        \Config\Services::registerModules();

        $this->restoreBaseline();
    }

    protected function tearDown(): void
    {
        $this->restoreBaseline();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // The page gate
    // ----------------------------------------------------------------

    public function testGuestIsRedirectedToLogin(): void
    {
        $result = $this->get('admin/settings/mode');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
    }

    public function testBuyerGetReceivesDeniedState(): void
    {
        $this->loginAs('buyer');

        $result = $this->get('admin/settings/mode');

        $result->assertStatus(403);
        $result->assertSee('Permission denied');
    }

    public function testAdminSeesTheOverviewOfTheSeededConfiguration(): void
    {
        $this->loginAs('admin');

        $result = $this->get('admin/settings/mode');

        $result->assertStatus(200);
        $result->assertSee('Marketplace operating mode', 'h1');
        $result->assertSee('MULTI_VENDOR');
        $result->assertSee('Current configuration');
        $result->assertSee('Open transition');
        $result->assertSee('None — the machine is at rest.');
        $result->assertSee('Request a transition');
        // The form never offers the CURRENT mode (a no-op target is
        // refused by the domain — the form simply never offers it).
        $result->assertSee('SINGLE_VENDOR');
    }

    // ----------------------------------------------------------------
    // The request action (the maker)
    // ----------------------------------------------------------------

    public function testAdminRequestsASingleVendorTransitionAndItLandsAwaitingApproval(): void
    {
        $this->loginAs('admin');

        $result = $this->post('admin/settings/mode/request', $this->withCsrf([
            'target_mode' => 'SINGLE_VENDOR',
            'reason'      => 'd28 surface lane',
        ]));

        $result->assertStatus(302);
        $result->assertRedirect();

        $row = db()->table('marketplace_mode_transitions')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertNotNull($row, 'The request round-trip lands its transition row.');
        self::assertSame('SINGLE_VENDOR', $row['to_mode']);
        self::assertSame('MULTI_VENDOR', $row['from_mode']);
        self::assertSame('AWAITING_APPROVAL', $row['status'], 'The single→multi direction has no local prerequisite; multi→single rides the guard.');
        self::assertNotNull($row['preflight_result'], 'The preflight snapshot rides the row.');

        $audit = db()->table('audit_logs')
            ->where('action', 'settings.marketplace_mode_transition_requested')
            ->get()
            ->getRowArray();
        self::assertNotNull($audit, 'The request round-trip is audit-recorded.');

        $outbox = db()->table('outbox_events')
            ->where('event_name', 'settings.marketplace_mode_transition_requested')
            ->get()
            ->getRowArray();
        self::assertNotNull($outbox, 'The request round-trip rides the transactional outbox.');
    }

    public function testARequestWithoutAReasonIsRefusedTyped(): void
    {
        $this->loginAs('admin');

        $result = $this->post('admin/settings/mode/request', $this->withCsrf([
            'target_mode' => 'SINGLE_VENDOR',
            'reason'      => '',
        ]));

        $result->assertStatus(302);
        self::assertStringContainsString('admin/settings/mode', (string) $result->getRedirectUrl());

        $this->assertSame(0, db()->table('marketplace_mode_transitions')->countAllResults(), 'Nothing lands for a reasonless request.');
    }

    public function testAnUnknownTargetModeIsRefusedTyped(): void
    {
        $this->loginAs('admin');

        $result = $this->post('admin/settings/mode/request', $this->withCsrf([
            'target_mode' => 'TRIPLE_VENDOR',
            'reason'      => 'typo lane',
        ]));

        $result->assertStatus(302);
        self::assertSame(0, db()->table('marketplace_mode_transitions')->countAllResults(), 'Nothing lands for an unknown mode.');
    }

    public function testASecondRequestWhileOneIsOpenAnswersTheTypedFlash(): void
    {
        $this->loginAs('admin');

        $this->post('admin/settings/mode/request', $this->withCsrf([
            'target_mode' => 'SINGLE_VENDOR',
            'reason'      => 'first',
        ]))->assertRedirect();

        $second = $this->post('admin/settings/mode/request', $this->withCsrf([
            'target_mode' => 'SINGLE_VENDOR',
            'reason'      => 'second',
        ]));

        $second->assertStatus(302);
        self::assertStringContainsString('admin/settings/mode', (string) $second->getRedirectUrl());
        self::assertSame(1, db()->table('marketplace_mode_transitions')->countAllResults(), 'The open-transition guard holds: one row.');
    }

    public function testABuyerPostingTheRequestIsForbidden(): void
    {
        $this->loginAs('buyer');

        $result = $this->post('admin/settings/mode/request', $this->withCsrf([
            'target_mode' => 'SINGLE_VENDOR',
            'reason'      => 'nope',
        ]));

        $result->assertStatus(302);
        self::assertSame(0, db()->table('marketplace_mode_transitions')->countAllResults(), 'Nothing lands for a buyer.');
    }

    // ----------------------------------------------------------------
    // The checker chain (approve → execute) + cancel
    // ----------------------------------------------------------------

    public function testTheApproveExecuteChainCompletesAndTheModeMoves(): void
    {
        // Request by a DIFFERENT admin session than the approver
        // (maker-checker A-09: the same actor is refused).
        $requester = $this->stageUserWithGroup('admin');
        $this->loginShieldUser($requester);

        $this->post('admin/settings/mode/request', $this->withCsrf([
            'target_mode' => 'SINGLE_VENDOR',
            'reason'      => 'd28 chain lane',
        ]))->assertRedirect();

        $transitionId = (int) db()->table('marketplace_mode_transitions')
            ->select('id')->orderBy('id', 'DESC')->limit(1)->get()->getRowArray()['id'];

        // The checker: a fresh admin session (a different actor).
        $checker = $this->stageUserWithGroup('admin');
        $this->loginShieldUser($checker);

        $approved = $this->post("admin/settings/mode/{$transitionId}/approve", $this->withCsrf([]));
        $approved->assertStatus(302);

        $row = db()->table('marketplace_mode_transitions')->where('id', $transitionId)->get()->getRowArray();
        self::assertSame('APPROVED', $row['status'], 'The checker\'s approve lands.');

        $executed = $this->post("admin/settings/mode/{$transitionId}/execute", $this->withCsrf([]));
        $executed->assertStatus(302);

        $row = db()->table('marketplace_mode_transitions')->where('id', $transitionId)->get()->getRowArray();
        self::assertSame('COMPLETED', $row['status'], 'The execution completes the machine.');

        $settings = db()->table('marketplace_settings')->where('id', 1)->get()->getRowArray();
        self::assertSame('SINGLE_VENDOR', $settings['operating_mode'], 'The operating mode HAS moved.');

        // The overview now renders the NEW mode and its fresh version.
        $result = $this->get('admin/settings/mode');
        $result->assertStatus(200);
        $result->assertSee('SINGLE_VENDOR');
    }

    public function testTheMakerCannotApproveTheirOwnTransition(): void
    {
        $this->loginAs('admin');

        $this->post('admin/settings/mode/request', $this->withCsrf([
            'target_mode' => 'SINGLE_VENDOR',
            'reason'      => 'maker lane',
        ]))->assertRedirect();

        $transitionId = (int) db()->table('marketplace_mode_transitions')
            ->select('id')->orderBy('id', 'DESC')->limit(1)->get()->getRowArray()['id'];

        // The SAME session approves its own request — A-09 refusal.
        $result = $this->post("admin/settings/mode/{$transitionId}/approve", $this->withCsrf([]));

        $result->assertStatus(302);
        self::assertStringContainsString('admin/settings/mode', (string) $result->getRedirectUrl());

        $row = db()->table('marketplace_mode_transitions')->where('id', $transitionId)->get()->getRowArray();
        self::assertSame('AWAITING_APPROVAL', $row['status'], 'The maker-checker guard holds: not approved.');
    }

    public function testTheRequesterCancelsTheirOpenTransition(): void
    {
        $this->loginAs('admin');

        $this->post('admin/settings/mode/request', $this->withCsrf([
            'target_mode' => 'SINGLE_VENDOR',
            'reason'      => 'cancel lane',
        ]))->assertRedirect();

        $transitionId = (int) db()->table('marketplace_mode_transitions')
            ->select('id')->orderBy('id', 'DESC')->limit(1)->get()->getRowArray()['id'];

        $result = $this->post("admin/settings/mode/{$transitionId}/cancel", $this->withCsrf([]));

        $result->assertStatus(302);

        $row = db()->table('marketplace_mode_transitions')->where('id', $transitionId)->get()->getRowArray();
        self::assertSame('CANCELLED', $row['status']);
        self::assertSame('MULTI_VENDOR', db()->table('marketplace_settings')->select('operating_mode')->where('id', 1)->get()->getRowArray()['operating_mode'], 'The mode never moved.');
    }

    public function testAnUnknownTransitionIdAnswersTheTypedFlash(): void
    {
        $this->loginAs('admin');

        $result = $this->post('admin/settings/mode/999999999/approve', $this->withCsrf([]));

        $result->assertStatus(302);
        self::assertStringContainsString('admin/settings/mode', (string) $result->getRedirectUrl());
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /**
     * The ModeTransitionIntegrationTest baseline: the marketplace
     * configuration is process-wide shared state — restore the seeded
     * interim posture (v1 MULTI_VENDOR) and clear the machine's rows.
     */
    private function restoreBaseline(): void
    {
        db()->table('marketplace_mode_transitions')->emptyTable();
        db()->table('marketplace_capability_overrides')->emptyTable();
        db()->table('marketplace_setting_versions')->where('version_number >', 1)->delete();
        db()->table('marketplace_settings')->where('id', 1)->update([
            'operating_mode'        => 'MULTI_VENDOR',
            'active_config_version' => 1,
            'status'                => 'ACTIVE',
            'updated_at'            => '2027-01-01 00:00:00',
        ]);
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

    private function stageUserWithGroup(string $group): \CodeIgniter\Shield\Entities\User
    {
        $suffix = bin2hex(random_bytes(4));

        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'mom_' . $group . '_' . $suffix,
            'email'    => 'mom_' . $group . '_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup($group);

        return $user;
    }

    /**
     * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — UserModel::save,
     *       User::addGroup, auth()->login (loginShieldUser seam).
     */
    private function loginAs(string $group): void
    {
        $this->loginShieldUser($this->stageUserWithGroup($group));
    }
}
