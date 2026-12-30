<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Finance;

use CodeIgniter\Test\FeatureTestTrait;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Modules\Finance\Application\Queries\CreatorStatementQuery;
use Modules\Finance\Domain\Entities\CreatorStatement;
use Modules\Finance\Infrastructure\DatabaseProvider;
use Modules\Finance\Infrastructure\Models\CreatorStatementModel;
use Modules\Finance\Infrastructure\Repositories\DatabaseCreatorStatementRepository;
use Tests\Support\Finance\FixedClock;
use Tests\Support\TestCase;

/**
 * Finance access control (FIN-003/004; CHK-003 discipline):
 *  - the creator sales + admin finance areas sit behind the session filter
 *    (guests are pushed to the login entry);
 *  - a creator sees OWN statements only — the creator-scoped query returns
 *    an empty page for a foreign creator (IDOR negative; the controller
 *    resolves the creator id from the actor, never client input);
 *  - /admin/finance requires FINANCE_LEDGER_READ — a buyer is denied by
 *    the Authorizer gate the controller consults.
 *
 * @covers FIN-003 FIN-004
 */
final class FinanceAccessTest extends TestCase
{
    use FeatureTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const CREATOR_A = 7;
    private const CREATOR_B = 9;

    private FixedClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        DatabaseProvider::migrate();

        $this->clock = new FixedClock();

        // Creator A owns one statement; creator B owns none.
        $statements = new DatabaseCreatorStatementRepository(new CreatorStatementModel(), $this->clock);

        $statements->insert(CreatorStatement::new(
            self::CREATOR_A,
            new \DateTimeImmutable('2026-12-01 00:00:00'),
            new \DateTimeImmutable('2026-12-31 23:59:59'),
            'USD',
            10000,
            1000,
            0,
            0,
            new \DateTimeImmutable('2026-12-18 12:00:00'),
        ));
    }

    protected function tearDown(): void
    {
        // Rows only, FK-safe (Tests\Support\Table::truncateMaster). The
        // runner-based DatabaseProvider::regress() reverts the WHOLE batch —
        // it wiped the shared schema for every later test.
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // Session gates (AUTH-004: creator/sales + admin/finance behind the
    // session filter)
    // ----------------------------------------------------------------

    public function testGuestIsRedirectedToLoginFromCreatorSales(): void
    {
        $result = $this->get('creator/sales');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString(
            'login',
            (string) $result->getRedirectUrl(),
            'The session filter pushes unauthenticated visitors to the login entry.',
        );
    }

    public function testGuestIsRedirectedToLoginFromAdminFinance(): void
    {
        $result = $this->get('admin/finance');

        $result->assertStatus(302);
        $result->assertRedirect();
        self::assertStringContainsString('login', (string) $result->getRedirectUrl());
    }

    // ----------------------------------------------------------------
    // FIN-CP02/F07 — authenticated-but-unauthorized denial proven over
    // HTTP (the audit's Authorizer-level caveat closed): a logged-in
    // buyer requesting /admin/finance gets the 403 denied state, never
    // a data leak
    // ----------------------------------------------------------------

    public function testAnAuthenticatedBuyerIsDeniedAdminFinanceOverHttp(): void
    {
        $buyer = $this->stageShieldUser('buyer');

        $this->loginShieldUser($buyer);

        $result = $this->get('admin/finance');

        $result->assertStatus(403);
        $result->assertSee('Permission denied', 'h2');
        $result->assertDontSee('Totals — last 30 days'); // the denied state renders no ledger data
    }

    public function testAnAuthenticatedCreatorIsDeniedAdminFinanceOverHttp(): void
    {
        $creator = $this->stageShieldUser('creator');

        $this->loginShieldUser($creator);

        $result = $this->get('admin/finance');

        $result->assertStatus(403);
        $result->assertSee('Permission denied', 'h2');
        $result->assertDontSee('Totals — last 30 days');
    }

    /**
     * Stage a real Shield principal in the given group (the
     * ReviewSubmitOwnTest stageUser + loginShieldUserById idiom).
     */
    /** @param array<string, string> $params */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }

    private function stageShieldUser(string $group): \CodeIgniter\Shield\Entities\User
    {
        helper('auth');

        $users  = model(\CodeIgniter\Shield\Models\UserModel::class);
        $suffix = bin2hex(random_bytes(4));

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => 'fin_access_' . $suffix,
            'email'    => 'fin_access_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $saved = $users->findById((int) $users->getInsertID());
        $saved?->addGroup($group);

        return $saved;
    }

    // ----------------------------------------------------------------
    // IDOR negative (creator B must never see creator A's statements)
    // ----------------------------------------------------------------

    /**
     * PM-RIDER-01 (PM-AUD-06 §2.4d): the payout form's currency allowlist
     * DERIVES from the closed marketplace list (SupportedCurrencies::ALL —
     * the same authority the command's assertSupported enforces) instead
     * of the hand-copied ['USD'] that had drifted against ALL =
     * ['IDR','USD'] — IDR passes the form's validation now (it always
     * passed the command's).
     */
    public function testThePayoutFormAcceptsEveryCurrencyTheClosedAllowlistCarries(): void
    {
        $this->loginShieldUser($this->stageShieldUser('creator'));

        $result = $this->post('creator/sales/payouts', $this->withCsrf([
            'amount'   => '25',
            'currency' => 'IDR',
            'reason'   => 'derived allowlist lane',
        ]));

        $result->assertStatus(302);

        $errors = session()->getFlashdata('errors') ?? [];

        self::assertArrayNotHasKey('currency', $errors, 'PM6-2.4d: IDR is a supported payout currency at the form — the derivation tracks the closed allowlist.');
    }

    public function testForeignCreatorSeesNoStatementsForAnotherCreator(): void
    {
        $query = new CreatorStatementQuery(
            new DatabaseCreatorStatementRepository(new CreatorStatementModel(), $this->clock),
        );

        $foreignPage = $query->listForCreator(self::CREATOR_B, \Common\Pagination\PageRequest::of(1, 10, 'newest'));

        self::assertSame(0, $foreignPage->total, 'Creator B sees zero of creator A\'s statements (IDOR).');
        self::assertSame([], $foreignPage->items);

        $ownPage = $query->listForCreator(self::CREATOR_A, \Common\Pagination\PageRequest::of(1, 10, 'newest'));

        self::assertSame(1, $ownPage->total, 'Creator A sees their own statement.');
    }

    // ----------------------------------------------------------------
    // Ledger read gate (FINANCE_LEDGER_READ — negative for a buyer)
    // ----------------------------------------------------------------

    public function testBuyerIsDeniedTheLedgerReadPermission(): void
    {
        $buyer = $this->actorContext(21, ['buyer'], []);

        self::assertFalse(
            Authorizer::forActor($buyer)->can(Permissions::FINANCE_LEDGER_READ),
            'A buyer never carries finance.ledger.read.',
        );

        $this->expectException(AuthorizationDeniedException::class);

        Authorizer::forActor($buyer)->requirePermission(Permissions::FINANCE_LEDGER_READ);
    }

    public function testCreatorActorCanReadTheirOwnSalesAreaButNotTheLedger(): void
    {
        $creator = $this->actorContext(self::CREATOR_A, ['creator'], [
            Permissions::CREATOR_SELF_READ,
            Permissions::FINANCE_PAYOUTS_REQUEST,
        ]);

        $authorizer = Authorizer::forActor($creator);

        self::assertTrue($authorizer->can(Permissions::CREATOR_SELF_READ));
        self::assertTrue($authorizer->can(Permissions::FINANCE_PAYOUTS_REQUEST), 'The creator group carries the payout request permission.');
        self::assertFalse($authorizer->can(Permissions::FINANCE_LEDGER_READ), 'A creator still cannot read the platform ledger.');
        self::assertFalse($authorizer->can(Permissions::FINANCE_PAYOUTS_APPROVE));
    }
}
