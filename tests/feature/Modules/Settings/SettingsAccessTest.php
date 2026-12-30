<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Settings;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\TestCase;

/**
 * HTTP behavior of the admin settings surface (PRD §6.14 SET tail, §13.2;
 * feature lane): session gating and the ADMIN_SETTINGS_MANAGE permission
 * gate (guests → login redirect; buyers → 403 denied state), plus the bulk
 * update happy path and per-key validation failure.
 *
 * There is NO Settings migration in this module (settings persist in the
 * codeigniter4/settings vendor table, applied at the owner gate) — the
 * sandbox runs on the ArraySettingStore fallback, so POST assertions check
 * behavior, not rows.
 *
 * Shield API usage (UserModel/User entity/addGroup/login) follows the
 * documented Shield 1.2 public API — NEEDS_REVIEW at the owner install
 * gate per ADR-0014 (mirrors the Notification module's feature helper).
 *
 * @covers \Modules\Settings\Presentation\Admin\SettingsController
 */
final class SettingsAccessTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Run all discoverable migrations once (Shield users/groups tables for
     * login) but never regress between tests. Settings needs none of its
     * own (vendor seam — see class docblock).
     */
    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    public function testGuestGetIsRedirectedToLogin(): void
    {
        $this->get('admin/settings')->assertRedirect();
    }

    public function testGuestPostIsRedirectedToLogin(): void
    {
        $this->post('admin/settings', $this->withCsrf($this->validPayload()))->assertRedirect();
    }

    public function testBuyerGetReceivesDeniedState(): void
    {
        $this->loginAs('buyer');

        $response = $this->get('admin/settings');
            $response->assertStatus(403);
            $response->assertSee('Permission denied');
    }

    public function testBuyerPostIsForbidden(): void
    {
        $this->loginAs('buyer');

        $response = $this->post('admin/settings', $this->withCsrf($this->validPayload()));
            $response->assertStatus(403);
            $response->assertSee('Permission denied');
    }

    public function testAdminGetShowsSettingsForm(): void
    {
        $this->loginAs('admin');

        $response = $this->get('admin/settings');
        $response->assertStatus(200);
        $response->assertSee('Marketplace settings');
        $response->assertSee('Marketplace.siteName');
        $response->assertSee('Reason (audit trail)');
    }

    public function testAdminPostBulkUpdateRedirectsWithSuccessFlash(): void
    {
        $this->loginAs('admin');

        $this->post('admin/settings', $this->withCsrf($this->validPayload()))->assertRedirect();

        // Next request renders the success flash (PRD §13.2 audited change).
        // withSession() snapshots the post-request $_SESSION (flashdata the
        // app just wrote) so the following call() — which resets $_SESSION —
        // restores it instead of a blank session.
        $this->withSession();

        $response = $this->get('admin/settings');
            $response->assertStatus(200);
            $response->assertSee('Marketplace settings saved.');
    }

    public function testAdminPostInvalidCurrencyRedirectsWithErrorFlash(): void
    {
        $this->loginAs('admin');

        $payload         = $this->validPayload();
        $payload['defaultCurrency'] = 'XXX'; // not in the ISO-4217 allow-list

        $this->post('admin/settings', $this->withCsrf($payload))->assertRedirect();

        $this->withSession(); // carry the error flash into the next request

        $response = $this->get('admin/settings');
            $response->assertStatus(200);
            $response->assertSee('defaultCurrency'); // per-key failure named in the flash
    }

    public function testAdminPostMissingReasonIsRejected(): void
    {
        $this->loginAs('admin');

        $payload = $this->validPayload();
        unset($payload['reason']);

        $this->post('admin/settings', $this->withCsrf($payload))->assertRedirect();

        $this->withSession(); // carry the validation-error flash into the next request

        $response = $this->get('admin/settings');
            $response->assertStatus(200);
            $response->assertSee('Reason');
    }

    /**
     * PM7-REM-01 (PM-AUD-07 PM7-SET-04): a POST that OMITS an optional
     * key is OFF-CONTRACT (the bulk form always posts all inputs) — the
     * omission must be a NO-OP, never a silent reset of the stored value.
     * The staged fee must survive an omission POST untouched.
     */
    public function testAnOmittedOptionalFieldLeavesTheStoredValueUnchanged(): void
    {
        \Config\Services::registerModules(); // the standing harness gap (PM4 lesson-5)

        $this->loginAs('admin');

        // Stage the operator's deliberate live fee first.
        $this->settingsService()->update(self::stagingAdmin(), 'platformFeePercent', '12.5', 'pm7-rem-01 lane staging');

        $payload = $this->validPayload();
        unset($payload['platformFeePercent']); // the off-contract omission

        $this->post('admin/settings', $this->withCsrf($payload))->assertRedirect();

        self::assertSame(12.5, $this->settingsService()->platformFeePercent());
    }

    /**
     * PM7-REM-01 (PM7-SET-04 pin): the real form's EXPLICIT empty box
     * still means fee OFF (TBD DEC-010) — the omission no-op and the
     * explicit-empty semantics stay distinct.
     */
    public function testAnExplicitlyEmptyFeeStillMeansOff(): void
    {
        \Config\Services::registerModules(); // the standing harness gap (PM4 lesson-5)

        $this->loginAs('admin');

        $this->settingsService()->update(self::stagingAdmin(), 'platformFeePercent', '12.5', 'pm7-rem-01 lane staging');

        $payload = $this->validPayload();
        $payload['platformFeePercent'] = ''; // the real form's explicit empty box

        $this->post('admin/settings', $this->withCsrf($payload))->assertRedirect();

        self::assertNull($this->settingsService()->platformFeePercent());
    }

    private function settingsService(): \Modules\Settings\Application\Contracts\SettingsServiceInterface
    {
        return \Modules\Settings\Config\Services::settingsService();
    }

    private static function stagingAdmin(): \Common\Authorization\ActorContext
    {
        return new \Common\Authorization\ActorContext(
            1,
            'admin@example.test',
            ['admin'],
            [\Common\Authorization\Permissions::ADMIN_SETTINGS_MANAGE],
            'req_pm7_rem_01',
        );
    }

    // --------------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------------

    /**
     * @return array<string, string>
     */
    private function validPayload(): array
    {
        return [
            'siteName'              => 'FontMarket Test',
            'platformFeePercent'    => '', // empty = fee off (TBD DEC-010)
            'downloadAttemptLimit'  => '0', // uncapped
            'downloadUrlTtlSeconds' => '300',
            'activePaymentProviders' => 'fake',
            'defaultCurrency'        => 'USD',
            'reason'                => 'feature-test baseline',
        ];
    }

    /**
     * CSRF token for POSTing through the global csrf filter.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }

    /**
     * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — UserModel::save,
     *       User::addGroup, auth()->login. Verify against the installed
     *       vendor at the owner gate; fixes are mechanical and local to
     *       this file (mirrors the Notification module's feature helper).
     */
    private function loginAs(string $group): void
    {
        $suffix = bin2hex(random_bytes(4));

        helper('auth'); // Shield's auth() helper (no-op-safe if absent)

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => $group . '_' . $suffix,
            'email'    => $group . '_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup($group);

        $this->loginShieldUser($user);
    }
}
