<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Common\Marketplace\CapabilityException;
use Common\Marketplace\MarketplaceKeys;
use Common\Marketplace\OperatingMode;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Settings\Domain\Contracts\MarketplaceConfigurationRepositoryInterface;
use Modules\Settings\Domain\Events\MarketplaceConfigurationPublished as ConfigurationPublished;
use Modules\Settings\Domain\OperatingMode\ConfigVersionConflict;
use Modules\Settings\Domain\OperatingMode\InvalidConfigurationDraft;
use Modules\Settings\Domain\OperatingMode\MarketplaceCapabilityRegistry;
use Modules\Settings\Domain\OperatingMode\MarketplaceConfigurationDraft;

/**
 * Publish the next marketplace configuration version (MOM-03, SSOT §6.3
 * publication invariant): validate the draft against the code-defined
 * registry, then inside ONE transaction — persist the immutable version
 * row, replace the current overrides, CAS the active-pointer swap
 * (optimistic concurrency), and write the audit record + outbox event.
 * A stale expected_config_version returns a typed conflict with NO
 * partial write.
 *
 * Mode changes are REJECTED here (InvalidConfigurationDraft): they go
 * through the transition state machine (MOM-05/06 batches). The
 * maker-checker split (draft by one actor, approval by another) is an
 * owner policy decision — today the publishing actor is recorded as both
 * created_by and approved_by on the version row.
 *
 * @covers MOM-03
 */
final class PublishMarketplaceConfiguration
{
    private const REASON_COLUMN_LIMIT = 500;

    public function __construct(
        private readonly MarketplaceConfigurationRepositoryInterface $configurations,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing ADMIN_SETTINGS_MANAGE
     * @throws CapabilityException          no active configuration (seed invariant breached)
     * @throws InvalidConfigurationDraft    unregistered key / mode-floor breach / mode change / bad reason
     * @throws ConfigVersionConflict        stale expected_config_version (no partial write)
     *
     * @param int $expectedConfigVersion the version the caller validated
     *        the draft against — a stale expectation returns the typed
     *        conflict with NO partial write (SSOT §6.3).
     *
     * @return int the published version number
     */
    public function handle(ActorContext $actor, MarketplaceConfigurationDraft $draft, int $expectedConfigVersion): int
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::ADMIN_SETTINGS_MANAGE);

        $active = $this->configurations->findActive(MarketplaceKeys::FONTMARKET);

        if ($active === null) {
            throw CapabilityException::configMissing(MarketplaceKeys::FONTMARKET);
        }

        if ($active->activeConfigVersion !== $expectedConfigVersion) {
            throw ConfigVersionConflict::expected($expectedConfigVersion, $active->activeConfigVersion);
        }

        $mode = OperatingMode::fromStored($draft->operatingMode);

        $this->validateDraft($draft, $mode, $active->operatingMode);

        $newVersion = AtomicTransaction::run(
            'marketplace_settings#' . $active->id,
            function () use ($active, $draft, $mode, $actor): int {
                $newVersion = $active->activeConfigVersion + 1;
                $now        = $this->clock->nowString();

                // (1) The immutable version snapshot — UNIQUE(setting,
                // version) serializes racing publishers of the same next
                // version.
                $this->insertVersionRow($active->id, $newVersion, $mode, $draft, $actor, $now);

                // (2) The CURRENT overrides for the scope (the version
                // row above is the immutable history; this table is the
                // resolver's live view) — stamped with the version this
                // publication creates.
                $this->replaceOverrides($active->id, $newVersion, $draft, $actor, $now);

                // (3) The active-pointer swap — compare-and-set on the
                // version we validated against: a raced publication moves
                // NOTHING (this transaction rolls back wholesale).
                $moved = db()->table('marketplace_settings')
                    ->where('id', $active->id)
                    ->where('active_config_version', $active->activeConfigVersion)
                    ->update([
                        'active_config_version' => $newVersion,
                        'updated_at'            => $now,
                    ]);

                if (db()->affectedRows() === 0) {
                    // The pointer raced past the version we validated
                    // against — report the LIVE value, move NOTHING.
                    $raced = db()->table('marketplace_settings')
                        ->select('active_config_version')
                        ->where('id', $active->id)
                        ->get()
                        ->getRowArray();

                    throw ConfigVersionConflict::expected(
                        $active->activeConfigVersion,
                        (int) ($raced['active_config_version'] ?? -1),
                    );
                }

                // (4) Audit + outbox join the same transaction (invariant 13/15).
                $this->audit->record(
                    'settings.marketplace_configuration_published',
                    'marketplace_settings',
                    $active->id,
                    [
                        'from_version'    => $active->activeConfigVersion,
                        'to_version'      => $newVersion,
                        'operating_mode'  => $mode->value,
                        'override_count'  => count($draft->overrides),
                        'decided_by'      => $actor->userId,
                        'correlation_id'  => $actor->correlationId,
                    ],
                );

                $this->outbox->append(new ConfigurationPublished(
                    $active->id,
                    $newVersion,
                    $mode->value,
                ));

                return $newVersion;
            },
        );

        // MOM-07 (§10): the marketplace cache generation bump AFTER the
        // atomic commit — a rollback never drops a live entry, and the
        // next hot read (resolver/provider/navigation) re-loads the new
        // version immediately.
        CacheAside::invalidate(CacheNamespaces::MARKETPLACE);

        return $newVersion;
    }

    /**
     * Draft-vs-registry validation (SSOT §4.2): every override key is
     * registered; an override may never enable a capability against the
     * target mode; reasons are present and within the column limit; and
     * the draft mode equals the active mode (mode changes are the
     * transition state machine's job, MOM-05/06).
     */
    private function validateDraft(MarketplaceConfigurationDraft $draft, OperatingMode $mode, OperatingMode $activeMode): void
    {
        if ($mode !== $activeMode) {
            throw InvalidConfigurationDraft::modeChangeRequiresTransition($activeMode, $mode);
        }

        foreach ($draft->overrides as $key => $override) {
            // Fail closed on unregistered keys — the registry is
            // code-defined (SSOT §4.1: database records may never define
            // capabilities).
            $capability = MarketplaceCapabilityRegistry::get($key);

            if ($override['enabled'] && ! $capability->allowsMode($mode)) {
                throw InvalidConfigurationDraft::overrideAgainstMode($key, $mode);
            }

            if (trim($override['reason']) === '') {
                throw InvalidConfigurationDraft::blankReason($key);
            }

            if (strlen($override['reason']) > self::REASON_COLUMN_LIMIT) {
                throw InvalidConfigurationDraft::reasonTooLong($key, self::REASON_COLUMN_LIMIT);
            }
        }
    }

    private function insertVersionRow(
        int $settingId,
        int $version,
        OperatingMode $mode,
        MarketplaceConfigurationDraft $draft,
        ActorContext $actor,
        string $now,
    ): void {
        db()->table('marketplace_setting_versions')->insert([
            'marketplace_setting_id' => $settingId,
            'version_number'         => $version,
            'operating_mode'         => $mode->value,
            'config_payload'         => json_encode([
                // Canonical snapshot shape v1 — the same shape the MOM-02
                // seed writes. Immutable after publication.
                'operating_mode'   => $mode->value,
                'registry_version' => MarketplaceCapabilityRegistry::REGISTRY_VERSION,
                'defaults'         => $this->frozenDefaults($mode),
                'overrides'        => $draft->overrides,
            ], JSON_THROW_ON_ERROR),
            'registry_version' => MarketplaceCapabilityRegistry::REGISTRY_VERSION,
            'status'           => 'PUBLISHED',
            'change_reason'    => sprintf('Published via PublishMarketplaceConfiguration by actor %d.', (int) $actor->userId),
            'created_by'      => $actor->userId,
            'approved_by'     => $actor->userId,
            'published_at'    => $now,
            'created_at'      => $now,
        ]);
    }

    /**
     * The registry defaults frozen into the snapshot: the mode's
     * default-on keys as true (off-defaults are implied by absence —
     * the resolver recomputes against the LIVE registry anyway).
     *
     * @return array<string, bool>
     */
    private function frozenDefaults(OperatingMode $mode): array
    {
        $defaults = [];

        foreach (MarketplaceCapabilityRegistry::all() as $key => $capability) {
            if ($capability->allowsMode($mode) && $capability->defaultFor($mode)) {
                $defaults[$key] = true;
            }
        }

        return $defaults;
    }

    private function replaceOverrides(
        int $settingId,
        int $configVersion,
        MarketplaceConfigurationDraft $draft,
        ActorContext $actor,
        string $now,
    ): void {
        db()->table('marketplace_capability_overrides')
            ->where('marketplace_setting_id', $settingId)
            ->delete();

        foreach ($draft->overrides as $key => $override) {
            db()->table('marketplace_capability_overrides')->insert([
                'marketplace_setting_id' => $settingId,
                'capability_key'          => $key,
                'enabled'                => $override['enabled'] ? 1 : 0,
                'reason'                 => $override['reason'],
                'config_version'         => $configVersion,
                'updated_by'             => $actor->userId,
                'updated_at'             => $now,
            ]);
        }
    }

}
