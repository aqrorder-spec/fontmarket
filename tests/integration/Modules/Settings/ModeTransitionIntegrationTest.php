<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Settings;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\Permissions;
use Common\Marketplace\MarketplaceKeys;
use Common\Marketplace\OperatingMode;
use Modules\Settings\Application\OperatingMode\ApproveModeTransition;
use Modules\Settings\Application\OperatingMode\CancelModeTransition;
use Modules\Settings\Application\OperatingMode\ExecuteModeTransition;
use Modules\Settings\Application\OperatingMode\ProjectSellerNavigation;
use Modules\Settings\Application\OperatingMode\PublishMarketplaceConfiguration;
use Modules\Settings\Application\OperatingMode\RequestModeTransition;
use Modules\Settings\Application\OperatingMode\ResolveCapabilities;
use Modules\Settings\Domain\OperatingMode\InvalidConfigurationDraft;
use Modules\Settings\Domain\OperatingMode\InvalidModeTransition;
use Modules\Settings\Domain\OperatingMode\MarketplaceConfigurationDraft;
use Modules\Settings\Infrastructure\Marketplace\DatabaseMarketplaceConfigurationRepository;
use Modules\Settings\Infrastructure\Marketplace\DatabaseModeTransitionPreflight;
use Modules\Settings\Infrastructure\Marketplace\DatabaseModeTransitionRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * The MOM-05/06 mode-transition state machine over the REAL migrated
 * schema (the SSOT §8/§13 TDD sequence, the T-lanes):
 *
 *   T-01 single→multi with missing prerequisites → BLOCKED with the
 *       explicit report; T-02 with local prerequisites → approval +
 *       execution + the new version; T-03 production credential items
 *       recorded PRODUCTION_VERIFICATION_REQUIRED (never passed on
 *       mocks); T-04..T-07 each multi→single blocker family isolated;
 *       T-08 all-clear → SINGLE; T-09 concurrent requests — one open
 *       transition; T-10 executor-crash recovery; T-11 postcondition
 *       failure never completes; T-12 reversal needs a NEW transition,
 *       never a mode-string flip.
 *
 * Plus A-08 (unauthorized request denied AND audited), A-09
 * (maker-checker), A-11 (idempotency key) and the no-op/cancel arms.
 *
 * Every lane restores the seeded interim baseline in tearDown — the
 * marketplace configuration is process-wide shared state.
 *
 * @covers MOM-05 MOM-06
 */
final class ModeTransitionIntegrationTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private RequestModeTransition $request;

    private ApproveModeTransition $approve;

    private CancelModeTransition $cancel;

    private ExecuteModeTransition $execute;

    protected function setUp(): void
    {
        parent::setUp();

        $this->restoreBaseline();

        $this->outbox = new SpyOutbox();
        $this->audit  = new SpyAuditWriter();

        $configurations = new DatabaseMarketplaceConfigurationRepository();
        $transitions    = new DatabaseModeTransitionRepository();
        $preflight      = new DatabaseModeTransitionPreflight();

        $this->request = new RequestModeTransition($configurations, $transitions, $preflight, $this->outbox, $this->audit, new FixedClock());
        $this->approve = new ApproveModeTransition($transitions, $this->outbox, $this->audit, new FixedClock());
        $this->cancel  = new CancelModeTransition($transitions, $this->audit, new FixedClock());
        $this->execute = new ExecuteModeTransition($configurations, $transitions, $preflight, $this->outbox, $this->audit, new FixedClock());
    }

    protected function tearDown(): void
    {
        $this->restoreBaseline();

        parent::tearDown();
    }

    // T-01 — single→multi, missing prerequisites: BLOCKED with the report.
    public function testT01SingleToMultiWithMissingPrerequisitesIsBlockedWithTheReport(): void
    {
        // Fixture posture: SINGLE (the transition machinery under test; the
        // real path to SINGLE is itself a transition — T-08's lane).
        db()->table('marketplace_settings')->where('id', 1)->update(['operating_mode' => 'SINGLE_VENDOR']);

        // No active commission rule staged → a REAL missing prerequisite.
        $transition = $this->request->handle($this->admin(1), OperatingMode::MULTI_VENDOR, 'T-01 lane');

        $this->assertSame('BLOCKED', $transition->status->value);

        $snapshot = json_decode((string) $transition->preflightResult, true, 512, JSON_THROW_ON_ERROR);
        $blocked  = array_column(array_filter($snapshot['checks'], static fn (array $c): bool => $c['blocked'] && $c['count'] > 0), 'check');

        $this->assertSame(['commission_rule_configured'], $blocked, 'the commission rule is the one missing local prerequisite');
        $this->assertStringContainsString('MISSING', (string) $transition->impactSummary);
    }

    // T-02 — single→multi, local prerequisites pass: approval + new version.
    public function testT02SingleToMultiWithLocalPrerequisitesProceedsThroughTheFullMachine(): void
    {
        db()->table('marketplace_settings')->where('id', 1)->update(['operating_mode' => 'SINGLE_VENDOR']);
        $this->stageActiveCommissionRule();

        $transition = $this->request->handle($this->admin(1), OperatingMode::MULTI_VENDOR, 'T-02 lane');

        $this->assertSame('AWAITING_APPROVAL', $transition->status->value);

        $approved = $this->approve->handle($this->admin(2), (int) $transition->id);
        $this->assertSame('APPROVED', $approved->status->value);

        $completed = $this->execute->handle($this->admin(2), (int) $transition->id);

        $this->assertSame('COMPLETED', $completed->status->value);

        // The mode + the active pointer landed.
        $settings = db()->table('marketplace_settings')->where('id', 1)->get()->getRowArray();
        $this->assertSame('MULTI_VENDOR', $settings['operating_mode']);
        $this->assertSame('2', (string) $settings['active_config_version']);

        // The new immutable version snapshot (target mode + its defaults).
        $version = db()->table('marketplace_setting_versions')
            ->where('marketplace_setting_id', 1)->where('version_number', 2)->get()->getRowArray();
        $this->assertNotNull($version);
        $this->assertSame('MULTI_VENDOR', (string) $version['operating_mode']);
        $payload = json_decode((string) $version['config_payload'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('MULTI_VENDOR', $payload['operating_mode']);
        $this->assertSame('1.0', (string) $version['registry_version']);

        // The full event chain: requested, approved, changed.
        $this->assertSame(
            ['settings.marketplace_mode_transition_requested', 'settings.marketplace_mode_transition_approved', 'settings.marketplace_operating_mode_changed'],
            $this->outbox->eventNames(),
        );

        // The audit chain at every step.
        $this->assertSame(
            ['settings.marketplace_mode_transition_requested', 'settings.marketplace_mode_transition_approved', 'settings.marketplace_operating_mode_changed', 'settings.marketplace_mode_transition_completed'],
            $this->audit->actions(),
        );
    }

    // T-03 — production credential items recorded, never passed on mocks.
    public function testT03ProductionCredentialItemsAreRecordedNotPassed(): void
    {
        db()->table('marketplace_settings')->where('id', 1)->update(['operating_mode' => 'SINGLE_VENDOR']);
        $this->stageActiveCommissionRule();

        $transition = $this->request->handle($this->admin(1), OperatingMode::MULTI_VENDOR, 'T-03 lane');

        $snapshot = json_decode((string) $transition->preflightResult, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(
            ['payment provider (PayPal) live credential verification — sandbox/mock evidence only', 'payout/bank provider live credential verification — sandbox/mock evidence only', 'cloud/S3 storage live credential verification — sandbox/mock evidence only'],
            $snapshot['production_verification_required'],
        );

        // They never block: the transition proceeds to AWAITING_APPROVAL.
        $this->assertSame('AWAITING_APPROVAL', $transition->status->value);

        // And they ride the impact summary (the owner-side gap stays open).
        $impact = json_decode((string) $transition->impactSummary, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(3, $impact['production_verification_required']);
    }

    // T-04 — multi→single blocked on an active seller.
    public function testT04MultiToSingleBlockedOnActiveSellers(): void
    {
        $this->stageActiveSeller();

        $transition = $this->request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'T-04 lane');

        $this->assertSame('BLOCKED', $transition->status->value);
        $this->assertBlockerNamed($transition, 'active_sellers');
    }

    // T-05 — multi→single blocked on an unsettled creator balance.
    public function testT05MultiToSingleBlockedOnUnsettledBalance(): void
    {
        $this->stageUnsettledBalance();

        $transition = $this->request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'T-05 lane');

        $this->assertSame('BLOCKED', $transition->status->value);
        $this->assertBlockerNamed($transition, 'unsettled_creator_balances');
    }

    // T-06 — multi→single blocked on a payout in flight.
    public function testT06MultiToSingleBlockedOnProcessingPayout(): void
    {
        $this->stagePayoutInFlight();

        $transition = $this->request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'T-06 lane');

        $this->assertSame('BLOCKED', $transition->status->value);
        $this->assertBlockerNamed($transition, 'payouts_in_flight');
    }

    // T-07 — multi→single blocked on an open dispute.
    public function testT07MultiToSingleBlockedOnOpenDispute(): void
    {
        $this->stageDisputedOrder();

        $transition = $this->request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'T-07 lane');

        $this->assertSame('BLOCKED', $transition->status->value);
        $this->assertBlockerNamed($transition, 'open_disputes');
    }

    // T-08 — multi→single with all obligations resolved: completes; the
    // shared refund surface survives; the seller surfaces fail closed.
    public function testT08MultiToSingleAllClearCompletesAndSharedSurfacesSurvive(): void
    {
        $transition = $this->request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'T-08 lane');
        $this->approve->handle($this->admin(2), (int) $transition->id);
        $completed = $this->execute->handle($this->admin(2), (int) $transition->id);

        $this->assertSame('COMPLETED', $completed->status->value);
        $this->assertSame('SINGLE_VENDOR', db()->table('marketplace_settings')->select('operating_mode')->where('id', 1)->get()->getRowArray()['operating_mode']);

        $resolver  = new ResolveCapabilities(new DatabaseMarketplaceConfigurationRepository());
        $sellerNav = new ProjectSellerNavigation($resolver);

        // The seller navigation disappears under SINGLE (A-01).
        $this->assertSame([], $sellerNav->sellerEntries($this->creator()));

        // The shared refund surface survives the mode (§2.1).
        $refund = $resolver->decide(MarketplaceKeys::FONTMARKET, 'refund_management');
        $this->assertTrue($refund->enabled);
    }

    // T-09 — concurrent requests: only one open transition at a time.
    public function testT09ConcurrentRequestsRefuseTheSecond(): void
    {
        $first = $this->request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'T-09 lane');

        try {
            $this->request->handle($this->admin(2), OperatingMode::SINGLE_VENDOR, 'T-09 racing request');
            $this->fail('a second open transition must be refused');
        } catch (InvalidModeTransition $refusal) {
            $this->assertStringContainsString((string) $first->id, $refusal->getMessage());
            $this->assertStringContainsString('still open', $refusal->getMessage());
        }

        // Exactly one transition row exists.
        $this->assertSame(1, db()->table('marketplace_mode_transitions')->countAllResults());
    }

    // T-10 — executor crash: an EXECUTING row without publication
    // recovers idempotently; no duplicate effects.
    public function testT10ExecutorCrashRecoversWithoutDuplicateEffects(): void
    {
        // Stage the crash: the request + approval ran, the claim landed
        // (EXECUTING), the publication never happened.
        $transition = $this->request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'T-10 lane');
        $this->approve->handle($this->admin(2), (int) $transition->id);
        db()->table('marketplace_mode_transitions')
            ->where('id', $transition->id)
            ->update(['status' => 'EXECUTING', 'started_at' => '2026-12-18 10:00:00']);

        $this->outbox->events = [];

        $recovered = $this->execute->handle($this->admin(2), (int) $transition->id);

        $this->assertSame('COMPLETED', $recovered->status->value);
        $this->assertSame('SINGLE_VENDOR', db()->table('marketplace_settings')->select('operating_mode')->where('id', 1)->get()->getRowArray()['operating_mode']);

        // Exactly ONE mode-changed event and ONE new version row — the
        // recovery produced no duplicate effects.
        $this->assertSame(['settings.marketplace_operating_mode_changed'], $this->outbox->eventNames());
        $this->assertSame(1, db()->table('marketplace_setting_versions')->where('version_number', 2)->countAllResults());
    }

    // T-11 — postcondition failure never marks completed. The §8.2 step-12
    // contract is exercised through its public verification surface: the
    // runtime state does NOT hold the transition's outcome (the mode
    // drifted after publication — the branch only fires on external
    // drift between the atomic publication and the completion marker).
    public function testT11PostconditionFailureFailsTheTransition(): void
    {
        $transition = $this->request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'T-11 lane');
        $this->approve->handle($this->admin(2), (int) $transition->id);
        db()->table('marketplace_mode_transitions')
            ->where('id', $transition->id)
            ->update(['status' => 'EXECUTING']);

        // External drift: the settings row does not hold the outcome the
        // transition claims (mode still MULTI at v1).
        $failed = $this->execute->verifyPostconditions($transition, $this->admin(2), 2);

        $this->assertSame('FAILED', $failed->status->value);
        $this->assertSame('POSTCONDITION_FAILED', $failed->failureCode);
        $this->assertStringContainsString('expected mode SINGLE_VENDOR @ v2', (string) $failed->failureDetail);

        // The audited failure is on the record.
        $this->assertContains('settings.marketplace_mode_transition_failed', $this->audit->actions());
    }

    // T-12 — a completed transition is never reversed by a mode-string
    // flip: the publisher refuses direct mode changes.
    public function testT12ReversalRequiresANewTransitionNeverAModeStringFlip(): void
    {
        $publisher = new PublishMarketplaceConfiguration(
            new DatabaseMarketplaceConfigurationRepository(),
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        );

        // The publisher's draft path refuses the mode change outright.
        try {
            $publisher->handle($this->admin(1), MarketplaceConfigurationDraft::fromArray([
                'operating_mode' => 'SINGLE_VENDOR',
                'overrides'      => [],
            ]), 1);
            $this->fail('the publisher must refuse a mode change');
        } catch (InvalidConfigurationDraft $refusal) {
            $this->assertStringContainsString('transition state machine', $refusal->getMessage());
        }
    }

    // A-08 — an unauthorized mode request is denied AND audited.
    public function testA08UnauthorizedModeRequestIsDeniedAndAudited(): void
    {
        try {
            $this->request->handle($this->buyer(), OperatingMode::SINGLE_VENDOR, 'A-08 lane');
            $this->fail('a buyer must not request a mode transition');
        } catch (\Common\Authorization\AuthorizationDeniedException $denied) {
            $this->assertStringContainsString('marketplace.mode.request', $denied->getMessage());
        }

        $this->assertContains('settings.marketplace_mode_transition_denied', $this->audit->actions());

        // Nothing moved.
        $this->assertSame(0, db()->table('marketplace_mode_transitions')->countAllResults());
    }

    // A-09 — maker-checker: the same actor cannot approve.
    public function testA09SameActorRequestAndApproveIsRejected(): void
    {
        $transition = $this->request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'A-09 lane');

        try {
            $this->approve->handle($this->admin(1), (int) $transition->id);
            $this->fail('maker-checker must refuse the same actor');
        } catch (InvalidModeTransition $refusal) {
            $this->assertStringContainsString('DIFFERENT users', $refusal->getMessage());
        }

        // The state gate held: still AWAITING_APPROVAL.
        $fresh = (new DatabaseModeTransitionRepository())->find((int) $transition->id);
        $this->assertSame('AWAITING_APPROVAL', $fresh->status->value);
    }

    // A-11 — a duplicate idempotency key returns the existing record, no
    // duplicate side effects.
    public function testA11DuplicateIdempotencyKeyReturnsTheExistingTransition(): void
    {
        $first = $this->request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'A-11 lane', 'mom56-key-1');

        $this->outbox->events = [];
        $this->audit->records = [];

        $second = $this->request->handle($this->admin(2), OperatingMode::SINGLE_VENDOR, 'A-11 duplicate', 'mom56-key-1');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, db()->table('marketplace_mode_transitions')->countAllResults());
        $this->assertSame([], $this->outbox->events);
        $this->assertSame([], $this->audit->records);
    }

    public function testANoOpTransitionIsRefused(): void
    {
        $this->expectException(InvalidModeTransition::class);
        $this->expectExceptionMessage('no-op');
        $this->request->handle($this->admin(1), OperatingMode::MULTI_VENDOR, 'no-op lane');
    }

    public function testCancelBeforeExecutionAndTerminalImmutability(): void
    {
        $transition = $this->request->handle($this->admin(1), OperatingMode::SINGLE_VENDOR, 'cancel lane');
        $this->approve->handle($this->admin(2), (int) $transition->id);

        $cancelled = $this->cancel->handle($this->admin(1), (int) $transition->id);
        $this->assertSame('CANCELLED', $cancelled->status->value);

        // Terminal states are immutable: approving a cancelled transition
        // is refused with the correction rule.
        try {
            $this->approve->handle($this->admin(3), (int) $transition->id);
            $this->fail('a terminal transition must be immutable');
        } catch (InvalidModeTransition $refusal) {
            $this->assertStringContainsString('NEW transition record', $refusal->getMessage());
        }
    }

    // ----------------------------------------------------------------
    // Staging
    // ----------------------------------------------------------------

    private function stageActiveCommissionRule(): void
    {
        db()->table('commission_rules')->insert([
            'name'               => 'mom56-lane-rule',
            'rate_basis_points'  => 1000,
            'currency'           => 'USD',
            'is_active'          => 1,
            'version'            => 1,
            'created_at'         => '2026-12-18 10:00:00',
            'updated_at'         => '2026-12-18 10:00:00',
        ]);
    }

    private function stageActiveSeller(): void
    {
        $userId = $this->stageUser('mom56-seller');

        db()->table('creator_stores')->insert([
            'user_id'      => $userId,
            'slug'         => 'mom56-lane-store',
            'display_name' => 'MOM56 Lane Store',
            'tagline'      => 'lane',
            'bio'          => 'lane',
            'created_at'   => '2026-12-18 10:00:00',
            'updated_at'   => '2026-12-18 10:00:00',
        ]);
    }

    private function stageUnsettledBalance(): void
    {
        $userId  = $this->stageUser('mom56-creator');
        $orderId = $this->stageOrder($userId, 'completed');

        db()->table('ledger_transactions')->insert([
            'txn_ref'    => 'mom56-lane-txn',
            'order_id'   => $orderId,
            'kind'       => 'order_settlement',
            'currency'   => 'USD',
            'source_key' => 'order:mom56-lane-order',
            'created_at' => '2026-12-18 10:00:00',
        ]);
        $txnId = (int) db()->insertID();

        db()->table('ledger_accounts')->insert([
            'owner_type' => 'creator',
            'creator_id' => $userId,
            'currency'   => 'USD',
            'account_key' => 'creator:' . $userId . ':USD',
            'created_at' => '2026-12-18 10:00:00',
            'updated_at' => '2026-12-18 10:00:00',
        ]);
        $accountId = (int) db()->insertID();

        db()->table('ledger_entries')->insert([
            'ledger_transaction_id' => $txnId,
            'ledger_account_id'     => $accountId,
            'direction'             => 'credit',
            'category'               => 'sale',
            'amount_minor'           => 500,
            'currency'               => 'USD',
            'created_at'             => '2026-12-18 10:00:00',
        ]);
    }

    private function stagePayoutInFlight(): void
    {
        $userId = $this->stageUser('mom56-payee');

        db()->table('payout_requests')->insert([
            'payout_ref'  => 'mom56-lane-payout',
            'creator_id'  => $userId,
            'amount_minor' => 500,
            'currency'    => 'USD',
            'status'      => 'requested',
            'requested_by' => $userId,
            'created_at'  => '2026-12-18 10:00:00',
            'updated_at'  => '2026-12-18 10:00:00',
        ]);
    }

    private function stageDisputedOrder(): void
    {
        $userId = $this->stageUser('mom56-buyer');
        $this->stageOrder($userId, 'disputed');
    }

    private function stageOrder(int $userId, string $status): int
    {
        db()->table('orders')->insert([
            'order_number'     => 'mom56-lane-order',
            'buyer_id'         => $userId,
            'status'           => $status,
            'currency'         => 'USD',
            'subtotal_minor'   => 500,
            'discount_minor'   => 0,
            'fee_minor'        => 0,
            'tax_minor'        => 0,
            'total_minor'      => 500,
            'idempotency_key'  => 'mom56-lane-order-key',
            'placed_at'        => '2026-12-18 10:00:00',
            'created_at'       => '2026-12-18 10:00:00',
            'updated_at'       => '2026-12-18 10:00:00',
        ]);

        return (int) db()->insertID();
    }

    private function stageUser(string $username): int
    {
        $existing = db()->table('users')->select('id')->where('username', $username)->get()->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        db()->table('users')->insert([
            'username' => $username,
            'email'    => $username . '@example.test',
            'active'   => 1,
        ]);

        return (int) db()->insertID();
    }

    /**
     * @param array<string, mixed> $actor
     *
     * @phpstan-param array{0: int, 1: list<string>, 2: list<string>} $actor
     */
    private function assertBlockerNamed(\Modules\Settings\Domain\OperatingMode\ModeTransition $transition, string $expected): void
    {
        $snapshot = json_decode((string) $transition->preflightResult, true, 512, JSON_THROW_ON_ERROR);
        $blocked  = array_column(array_filter(
            $snapshot['checks'],
            static fn (array $check): bool => $check['blocked'] && $check['count'] > 0,
        ), 'check');

        $this->assertContains($expected, $blocked, sprintf('the %s blocker must be named in the report', $expected));
    }

    private function admin(int $id): \Common\Authorization\ActorContext
    {
        return $this->actorContext($id, ['admin'], ['*']);
    }

    private function buyer(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(99, ['buyer'], [Permissions::CHECKOUT_EXECUTE]);
    }

    private function creator(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(21, ['creator'], [
            Permissions::CREATOR_SELF_READ,
            Permissions::FINANCE_PAYOUTS_REQUEST,
            Permissions::CATALOG_PRODUCTS_VIEW_OWN,
            Permissions::ASSETS_UPLOAD,
        ]);
    }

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

        // The staged blocker rows (only what these lanes stage — the ledger
        // cleanup keys on the mom56-% staging users so no other lane's
        // ledger data is ever touched).
        db()->table('commission_rules')->where('name', 'mom56-lane-rule')->delete();
        db()->table('creator_stores')->where('slug', 'mom56-lane-store')->delete();
        $stagedAccountIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            db()->table('ledger_accounts a')
                ->select('a.id')
                ->join('users u', 'u.id = a.creator_id')
                ->where('a.owner_type', 'creator')
                ->like('u.username', 'mom56-', 'after')
                ->get()
                ->getResultArray(),
        );

        if ($stagedAccountIds !== []) {
            db()->table('ledger_entries')->whereIn('ledger_account_id', $stagedAccountIds)->delete();
            db()->table('ledger_accounts')->whereIn('id', $stagedAccountIds)->delete();
        }
        db()->table('ledger_transactions')->where('txn_ref', 'mom56-lane-txn')->delete();
        db()->table('payout_requests')->where('payout_ref', 'mom56-lane-payout')->delete();
        db()->table('orders')->where('order_number', 'mom56-lane-order')->delete();
    }
}
