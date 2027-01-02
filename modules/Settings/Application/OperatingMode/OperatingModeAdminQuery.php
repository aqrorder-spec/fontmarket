<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use Common\Marketplace\MarketplaceKeys;
use Modules\Settings\Domain\Contracts\MarketplaceConfigurationRepositoryInterface;
use Modules\Settings\Domain\Contracts\ModeTransitionRepositoryInterface;
use Modules\Settings\Domain\OperatingMode\ModeTransition;

/**
 * The admin read seam over the MOM state (D28-MOM-SURFACE-01): the
 * ACTIVE configuration + the OPEN transition + the bounded recent
 * history — the ViewModel rows the /admin/settings/mode page renders.
 *
 * Deliberately NOT cached (the curation-surface posture: the page that
 * acts on the transition state must see it fresh; the ACTIVE-config
 * consumer path rides the cache-aware repository on its own).
 *
 * Read-only; the write commands own the authoritative permission gates.
 *
 * @covers MOM-01..08 (the admin read half)
 */
final class OperatingModeAdminQuery
{
    private const HISTORY_LIMIT = 20;

    public function __construct(
        private readonly MarketplaceConfigurationRepositoryInterface $configurations,
        private readonly ModeTransitionRepositoryInterface $transitions,
    ) {
    }

    /**
     * The one-page overview: current mode/version, the open transition
     * (if any), and the recent history.
     *
     * @return array{
     *     configuration: array<string, mixed>|null,
     *     openTransition: array<string, mixed>|null,
     *     recent: list<array<string, mixed>>
     * }
     */
    public function overview(string $marketplaceKey = MarketplaceKeys::FONTMARKET): array
    {
        $active = $this->configurations->findActive($marketplaceKey);

        $configuration = $active === null ? null : [
            'id'              => $active->id,
            'marketplace_key' => $active->marketplaceKey,
            'scope_type'      => $active->scopeType,
            'scope_key'       => $active->scopeKey,
            'operating_mode'  => $active->operatingMode->value,
            'version'         => $active->activeConfigVersion,
            'status'          => $active->status,
            'overrides'       => count($active->overrides),
        ];

        $open = $active === null
            ? null
            : $this->transitions->findOpenForSetting($active->id);

        $recent = $active === null
            ? []
            : $this->transitions->listRecentForSetting($active->id, self::HISTORY_LIMIT);

        return [
            'configuration'   => $configuration,
            'openTransition'  => $open === null ? null : $this->transitionView($open),
            'recent'          => array_map(
                fn (ModeTransition $transition): array => $this->transitionView($transition),
                $recent,
            ),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function findTransitionRow(int $id): ?array
    {
        $transition = $this->transitions->find($id);

        return $transition === null ? null : $this->transitionView($transition);
    }

    /**
     * One transition's ViewModel row (scalars only — the view contract).
     */
    private function transitionView(ModeTransition $transition): array
    {
        return [
            'id'                => $transition->id,
            'marketplace_setting_id' => $transition->marketplaceSettingId,
            'from_mode'         => $transition->fromMode->value,
            'to_mode'           => $transition->toMode->value,
            'status'            => $transition->status->value,
            'open'              => $transition->isOpen(),
            'preflight_result'  => $transition->preflightResult,
            'impact_summary'    => $transition->impactSummary,
            'requested_by'      => $transition->requestedBy,
            'approved_by'       => $transition->approvedBy,
            'executed_by'       => $transition->executedBy,
            'idempotency_key'   => $transition->idempotencyKey,
            'failure_code'      => $transition->failureCode,
            'failure_detail'    => $transition->failureDetail,
            'requested_at'      => $transition->requestedAt,
            'approved_at'       => $transition->approvedAt,
            'started_at'        => $transition->startedAt,
            'completed_at'      => $transition->completedAt,
        ];
    }
}
