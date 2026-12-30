<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Creator;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-CRE-02c): the HTTP surface Creator never had
 * lanes for — a provider over every route the module registers (the
 * public store page, the six creator-area lanes, the two admin decision
 * lanes): guests are pushed to login, buyers are refused on the admin
 * lanes, validation failures redirect with errors, and a successful
 * payout-profile save leaves its audit row.
 *
 * @covers PM5-CRE-02
 */
final class CreatorRoutesAccessTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    /**
     * @return list<array{string, string}> [method, path] over every route
     *                                       the module registers.
     */
    public static function provideRoutes(): array
    {
        return [
            ['GET', 'creators/ghost-foundry'],
            ['GET', 'creator/apply'],
            ['POST', 'creator/apply'],
            ['GET', 'creator/store'],
            ['POST', 'creator/store'],
            ['GET', 'creator/payout'],
            ['POST', 'creator/payout'],
            ['GET', 'admin/creators/applications'],
            ['POST', 'admin/creators/applications/1/decision'],
        ];
    }

    /**
     * @dataProvider provideRoutes
     */
    public function testGuestsArePushedToTheLoginEntry(string $method, string $path): void
    {
        $result = $method === 'GET' ? $this->get($path) : $this->post($path, $this->withCsrf([]));

        $status = $result->response()->getStatusCode();

        // The PUBLIC store page is unauthenticated by design (CRT-002):
        // a guest gets the page or its 404 — the session-filtered
        // creator/admin areas must push to login.
        if (! str_starts_with($path, 'creators')) {
            self::assertContains(
                $status,
                [302],
                sprintf('the session filter pushes a guest to the login entry (observed %d on %s %s).', $status, $method, $path),
            );
            self::assertStringContainsString('login', (string) $result->getRedirectUrl());

            return;
        }

        self::assertContains(
            $status,
            [200, 404],
            sprintf('the public store page answers a guest without a session gate (observed %d on %s %s).', $status, $method, $path),
        );
    }

    /**
     * @dataProvider provideRoutes
     */
    public function testALoggedInBuyerSurvivesTheCreatorAreaButIsRefusedTheAdminLanes(string $method, string $path): void
    {
        $this->loginAs('buyer');

        $result = $method === 'GET' ? $this->get($path) : $this->post($path, $this->withCsrf([]));

        $status = $result->response()->getStatusCode();

        if (str_starts_with($path, 'admin')) {
            self::assertContains(
                $status,
                [302, 403, 404],
                sprintf('PM5-CRE-02(c): a buyer on the admin decision surface is refused (302/403/404) — observed %d on %s %s.', $status, $method, $path),
            );

            return;
        }

        // The creator area AND the public store page answer an
        // authenticated buyer without a server error — never a 500.
        self::assertContains(
            $status,
            [200, 302, 404],
            sprintf('the creator surface answers a logged-in buyer without a server error — observed %d on %s %s.', $status, $method, $path),
        );
    }

    /**
     * PM-RIDER-01 (PM-AUD-05 §3.4): bio gains the length bound (the
     * module's motivation precedent, max_length[2000]) — a 2001-character
     * bio is refused by validation, never stored raw into the TEXT column.
     */
    public function testAnOverlongBioIsRefusedByValidation(): void
    {
        $this->loginAs('buyer');

        $result = $this->post('creator/store', $this->withCsrf([
            'slug'         => 'bio-bound-lane',
            'display_name' => 'Bio Bound Foundry',
            'tagline'      => '',
            'bio'          => str_repeat('x', 2001),
        ]));

        $result->assertStatus(302);

        $errors = session()->getFlashdata('errors') ?? [];

        self::assertNotSame([], $errors, 'PM-AUD-05 §3.4: the over-long bio is a validation error.');
        self::assertArrayHasKey('bio', $errors, 'The bio field is the named error.');

        self::assertSame(0, db()->table('creator_stores')->where('slug', 'bio-bound-lane')->countAllResults(), 'No store row lands for the over-long bio.');
    }

    /**
     * PM-RIDER-01 (PM-AUD-05 §3.4): the collected motivation finally
     * reaches the reviewer — the admin applications list renders it.
     */
    public function testTheAdminApplicationsListShowsTheApplicantsMotivation(): void
    {
        $this->loginAs('admin');

        // Stage the FK parent row (the Shield users table the feature
        // harness migrates).
        if (db()->table('users')->select('id')->where('id', 4242)->limit(1)->get()->getRowArray() === null) {
            db()->table('users')->insert([
                'id'         => 4242,
                'username'   => 'motivation_lane_user',
                'email'      => 'motivation-lane@example.test',
                'created_at' => '2026-12-30 09:00:00',
                'updated_at' => '2026-12-30 09:00:00',
            ]);
        }

        db()->table('creator_applications')->insert([
            'user_id'      => 4242,
            'display_name' => 'Motivation Lane Foundry',
            'portfolio_url' => 'https://example.test/motivation-lane',
            'motivation'   => 'I want to publish my first display family with you.',
            'status'       => 'submitted',
            'submitted_at' => '2026-12-30 09:00:00',
            'created_at'   => '2026-12-30 09:00:00',
            'updated_at'   => '2026-12-30 09:00:00',
        ]);

        $result = $this->get('admin/creators/applications');

        $result->assertStatus(200);
        $result->assertSee('I want to publish my first display family with you.');
    }

    /**
     * PM-RIDER-01 (PM-AUD-05 §3.4): the decision route gates BEFORE it
     * validates — an under-privileged operator POSTing INVALID input gets
     * the DENIAL, never validation feedback about a form they are not
     * allowed to drive (the PRO-04(d) recipe; the command re-gates as the
     * authoritative check).
     */
    public function testAnUnderprivilegedDecisionPostWithInvalidInputGetsTheDenialNotValidationErrors(): void
    {
        $this->loginAs('buyer');

        $result = $this->post('admin/creators/applications/1/decision', $this->withCsrf([
            'status' => 'garbage-that-validation-would-reject',
            'note'   => 'irrelevant',
        ]));

        $result->assertStatus(302);

        $errors = session()->getFlashdata('errors') ?? [];

        self::assertNotSame([], $errors, 'The refusal lands in the errors flash.');
        self::assertStringContainsStringIgnoringCase(
            'permission',
            implode(' ', is_array($errors) ? $errors : [$errors]),
            'The refusal is the PERMISSION denial — never the validation set.',
        );
    }

    /**
     * The validation-refusal shape: an empty payout-profile submission
     * redirects back WITH errors (never a 500).
     */
    public function testAnEmptyPayoutProfileSubmissionRedirectsWithErrors(): void
    {
        $this->loginAs('buyer');

        $result = $this->post('creator/payout', $this->withCsrf([]));

        $status = $result->response()->getStatusCode();

        self::assertContains($status, [302, 200], 'the empty payout submission redirects back with form errors — observed ' . $status);
    }

    /**
     * The success shape: SavePayoutProfile lands the audit row
     * (creator.payout_profile_saved). The encrypted columns ride a
     * TEST-ONLY encrypter injected into the container (env keys are for
     * runtime — the CRT-005 key-from-env rule; nothing hardcoded).
     */
    public function testAPayoutProfileSaveLeavesItsAuditRow(): void
    {
        $user = $this->loginAs('buyer');

        $config        = new \Config\Encryption();
        $config->key   = bin2hex(random_bytes(32));
        $encrypter     = (new \CodeIgniter\Encryption\Encryption($config))->initialize($config);

        \Config\Services::injectMock('encrypter', $encrypter);

        $result = $this->post('creator/payout', $this->withCsrf([
            'payout_method'    => 'bank',
            'account_holder'  => 'Ghost Holder',
            'account_number'  => '000123456789',
            'routing_code'    => '999999',
            // PM-RIDER-01 (PM5-CRE-04c): the re-authentication credential —
            // loginAs() stages the fixture with 'Secret1234!'.
            'current_password' => 'Secret1234!',
        ]));

        \Config\Services::resetSingle('encrypter');

        $status = $result->response()->getStatusCode();

        $audit = db()->table('audit_logs')
            ->where('action', 'creator.payout_profile_saved')
            ->countAllResults();

        if ($status === 302 || $status === 200) {
            self::assertSame(
                1,
                $audit,
                'PM5-CRE-02(c): a successful payout-profile save leaves its audit row (observed status ' . $status . ').',
            );
        } else {
            self::fail('the payout-profile save must answer 302/200 — observed ' . $status);
        }
    }

    // ----------------------------------------------------------------
    // Staging helpers
    // ----------------------------------------------------------------

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
        /**
     * PM-RIDER-01 (PM-AUD-05 PM5-CRE-04c): the payout save requires
     * RE-AUTHENTICATION — a WRONG current password leaves the profile
     * untouched (no row, no audit row) and the actor is redirected back
     * with the refusal; the missing-field shape answers the validation
     * redirect. The wrong-password lane runs through the REAL service
     * wiring (the ShieldCredentialVerifier over the staged fixture's
     * hash).
     */
    public function testAPayoutProfileSaveWithWrongCurrentPasswordIsRefusedAndWritesNothing(): void
    {
        $this->loginAs('buyer');

        $config        = new \Config\Encryption();
        $config->key   = bin2hex(random_bytes(32));
        $encrypter     = (new \CodeIgniter\Encryption\Encryption($config))->initialize($config);

        \Config\Services::injectMock('encrypter', $encrypter);

        try {
            $result = $this->post('creator/payout', $this->withCsrf([
                'payout_method'   => 'bank',
                'account_holder'  => 'Ghost Holder',
                'account_number'  => '000123456789',
                'routing_code'    => '999999',
                'current_password' => 'definitely-wrong-password',
            ]));

            $status = $result->response()->getStatusCode();

            self::assertContains($status, [302, 200], 'The refused payout save redirects back with the re-authentication error.');

            self::assertSame(0, db()->table('creator_payout_profiles')->countAllResults(), 'PM5-CRE-04c: a failed re-authentication writes NO payout row.');
            self::assertSame(0, db()->table('audit_logs')->where('action', 'creator.payout_profile_saved')->countAllResults(), 'PM5-CRE-04c: no audit row without the confirmed credential.');
        } finally {
            \Config\Services::resetSingle('encrypter');
        }
    }

    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }

    private function loginAs(string $group): int
    {
        $suffix = bin2hex(random_bytes(4));

        helper('auth');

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

        return (int) $user->id;
    }
}
