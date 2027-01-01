<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Creator;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\Permissions;
use Common\Marketplace\CapabilityException;
use Modules\Creator\Application\DecideApplication;
use Modules\Creator\Application\SubmitApplication;
use Modules\Creator\Domain\Enums\ApplicationStatus;
use Modules\Creator\Infrastructure\Repositories\CreatorApplicationRepository;
use Modules\Settings\Application\OperatingMode\PublishMarketplaceConfiguration;
use Modules\Settings\Domain\OperatingMode\MarketplaceConfigurationDraft;
use Modules\Settings\Infrastructure\Marketplace\DatabaseMarketplaceConfigurationRepository;
use Tests\Support\Creator\CreatorTestDatabase;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\Creator\SpyCreatorGroupGranter;
use Tests\Support\TestCase;

/**
 * The MOM-03 enforcement exemplar (the SSOT §7.3's own example): Creator
 * DecideApplication is guarded by the 'seller_onboarding' capability —
 *
 *   - under the seeded interim posture (MULTI_VENDOR, defaults on) the
 *     decision flow is UNCHANGED (zero behavior change);
 *   - once an approved override disables seller onboarding, the decision
 *     refuses with the typed capability refusal BEFORE authorization —
 *     a platform-level OFF is authoritative for every actor, moderator
 *     included — and NOTHING moves (no state change, no outbox event, no
 *     audit row, no group grant).
 *
 * @covers MOM-03
 */
final class CreatorApplicationCapabilityGateTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Creator';

    private const APPLICANT = 7;
    private const MODERATOR = 2;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private SpyCreatorGroupGranter $granter;

    protected function setUp(): void
    {
        parent::setUp();

        CreatorTestDatabase::stage([self::APPLICANT, self::MODERATOR]);

        $this->outbox  = new SpyOutbox();
        $this->audit   = new SpyAuditWriter();
        $this->granter = new SpyCreatorGroupGranter();
    }

    protected function tearDown(): void
    {
        // Restore the seeded interim posture for the rest of the suite.
        db()->table('marketplace_capability_overrides')->emptyTable();
        db()->table('marketplace_setting_versions')->where('version_number >', 1)->delete();
        db()->table('marketplace_settings')->where('id', 1)->update([
            'operating_mode'        => 'MULTI_VENDOR',
            'active_config_version' => 1,
            'status'                => 'ACTIVE',
            'updated_at'            => '2027-01-01 00:00:00',
        ]);

        parent::tearDown();
    }

    public function testDecisionFlowIsUnchangedUnderTheSeededPosture(): void
    {
        $applicationId = $this->submittedApplication();

        $this->decide()->handle($this->moderator(), $applicationId, ApplicationStatus::UNDER_REVIEW);
        $decided = $this->decide()->handle(
            $this->moderator(),
            $applicationId,
            ApplicationStatus::APPROVED,
        );

        $this->assertSame('approved', $decided->statusValue());
        $this->assertSame(['creator.application_approved'], $this->outbox->eventNames());
        $this->assertSame([self::APPLICANT], $this->granter->grants);
    }

    public function testDisabledSellerOnboardingRefusesBeforeAuthorizationAndWritesNothing(): void
    {
        // Stage the application BEFORE the capability goes OFF — with
        // seller_onboarding disabled even the submission is refused
        // (the A-03 lane below proves that half).
        $applicationId = $this->submittedApplication();

        // An approved v2 turns seller onboarding OFF.
        $publisher = new PublishMarketplaceConfiguration(
            new DatabaseMarketplaceConfigurationRepository(),
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        );
        $publisher->handle(
            $this->admin(),
            MarketplaceConfigurationDraft::fromArray([
                'operating_mode' => 'MULTI_VENDOR',
                'overrides'      => [
                    'seller_onboarding' => ['enabled' => false, 'reason' => 'onboarding paused'],
                ],
            ]),
            1,
        );

        try {
            $this->decide()->handle(
                $this->moderator(),
                $applicationId,
                ApplicationStatus::APPROVED,
            );
            $this->fail('seller_onboarding off must refuse the decision');
        } catch (CapabilityException $refusal) {
            $this->assertSame(CapabilityException::CAPABILITY_DISABLED, $refusal->errorCode);
        }

        // NOTHING moved: the application is still submitted, no event,
        // no audit, no grant.
        $row = db()->table('creator_applications')
            ->select('status')->where('id', $applicationId)->get()->getRowArray();
        $this->assertSame('submitted', $row['status']);
        $this->assertSame([], $this->outbox->eventNames());
        $this->assertSame([], $this->audit->actions());
        $this->assertSame([], $this->granter->grants);
    }

    public function testDisabledSellerOnboardingRefusesTheSubmissionBeforeAnythingMoves(): void
    {
        // A-03 (the seller-side half): an approved v2 turns seller
        // onboarding OFF.
        $publisher = new PublishMarketplaceConfiguration(
            new DatabaseMarketplaceConfigurationRepository(),
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        );
        $publisher->handle(
            $this->admin(),
            MarketplaceConfigurationDraft::fromArray([
                'operating_mode' => 'MULTI_VENDOR',
                'overrides'      => [
                    'seller_onboarding' => ['enabled' => false, 'reason' => 'onboarding paused'],
                ],
            ]),
            1,
        );

        $submit = new SubmitApplication(
            new CreatorApplicationRepository(new FixedClock()),
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
            service('capabilityGuard'),
        );

        try {
            $submit->handle($this->applicant(), 'Ghost Foundry');
            $this->fail('seller_onboarding off must refuse the submission');
        } catch (CapabilityException $refusal) {
            $this->assertSame(CapabilityException::CAPABILITY_DISABLED, $refusal->errorCode);
        }

        // NOTHING moved: no application row for the applicant.
        $rows = db()->table('creator_applications')
            ->where('user_id', self::APPLICANT)->countAllResults();
        $this->assertSame(0, $rows);
    }

    public function testTheCapabilityGatePrecedesThePermissionCheck(): void
    {
        // Stage BEFORE the capability goes OFF (the submission shares the
        // gate — A-03).
        $applicationId = $this->submittedApplication();

        $publisher = new PublishMarketplaceConfiguration(
            new DatabaseMarketplaceConfigurationRepository(),
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
        );
        $publisher->handle(
            $this->admin(),
            MarketplaceConfigurationDraft::fromArray([
                'operating_mode' => 'MULTI_VENDOR',
                'overrides'      => [
                    'seller_onboarding' => ['enabled' => false, 'reason' => 'onboarding paused'],
                ],
            ]),
            1,
        );

        // A bystander WITHOUT the decide permission still gets the
        // CAPABILITY refusal (not an authorization denial): the platform
        // gate is authoritative for every actor.
        try {
            $this->decide()->handle(
                $this->bystander(),
                $applicationId,
                ApplicationStatus::APPROVED,
            );
            $this->fail('expected the capability refusal, not a permission failure');
        } catch (CapabilityException $refusal) {
            $this->assertSame(CapabilityException::CAPABILITY_DISABLED, $refusal->errorCode);
        }
    }

    private function decide(): DecideApplication
    {
        return new DecideApplication(
            new CreatorApplicationRepository(new FixedClock()),
            $this->outbox,
            $this->audit,
            new FixedClock(),
            $this->granter,
            service('capabilityGuard'),
        );
    }

    private function submittedApplication(): int
    {
        $submit = new SubmitApplication(
            new CreatorApplicationRepository(new FixedClock()),
            new SpyOutbox(),
            new SpyAuditWriter(),
            new FixedClock(),
            service('capabilityGuard'),
        );

        return (int) $submit->handle($this->applicant(), 'Ghost Foundry')->id;
    }

    private function applicant(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(self::APPLICANT, ['buyer'], [Permissions::CHECKOUT_EXECUTE]);
    }

    private function moderator(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(
            self::MODERATOR,
            ['moderator'],
            [Permissions::CREATOR_APPLICATIONS_DECIDE, Permissions::CATALOG_PUBLIC_READ],
        );
    }

    private function bystander(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(9, ['buyer'], [Permissions::CHECKOUT_EXECUTE]);
    }

    private function admin(): \Common\Authorization\ActorContext
    {
        return $this->actorContext(1, ['admin'], [Permissions::ADMIN_SETTINGS_MANAGE]);
    }
}
