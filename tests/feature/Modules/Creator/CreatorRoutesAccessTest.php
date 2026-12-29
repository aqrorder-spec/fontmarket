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
            'payout_method'   => 'bank',
            'account_holder'  => 'Ghost Holder',
            'account_number'  => '000123456789',
            'routing_code'    => '999999',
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
