<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use Common\Contracts\CapabilityResolverInterface;
use Common\Marketplace\CapabilityDecision;
use Common\Marketplace\CapabilityException;
use Modules\Settings\Domain\Contracts\MarketplaceConfigurationRepositoryInterface;
use Modules\Settings\Domain\OperatingMode\ActiveMarketplaceConfiguration;
use Modules\Settings\Domain\OperatingMode\MarketplaceCapabilityRegistry;

/**
 * The capability resolver core (MOM-03, SSOT §4.2 resolution precedence:
 * registry identity -> active configuration -> prerequisite closure).
 *
 * Every decision is the structured CapabilityDecision (§4.3 — never a
 * bare boolean): the reason, operating mode, config version and missing
 * prerequisites travel with the verdict. Unknown keys resolve to an
 * UNKNOWN_CAPABILITY decision (fail closed, the guard refuses them);
 * a missing active configuration throws (the seeded v1 makes that an
 * invariant breach).
 *
 * @covers MOM-03
 */
final class ResolveCapabilities implements CapabilityResolverInterface
{
    public function __construct(
        private readonly MarketplaceConfigurationRepositoryInterface $configurations,
    ) {
    }

    /**
     * @param list<string> $capabilityKeys
     *
     * @return array<string, CapabilityDecision> by requested key
     */
    public function decideMany(string $marketplaceKey, array $capabilityKeys): array
    {
        $configuration = $this->configurations->findActive($marketplaceKey);

        if ($configuration === null) {
            throw CapabilityException::configMissing($marketplaceKey);
        }

        $memo = [];

        $decisions = [];
        foreach ($capabilityKeys as $key) {
            $decisions[$key] = $this->resolve((string) $key, $configuration, $memo);
        }

        return $decisions;
    }

    public function decide(string $marketplaceKey, string $capabilityKey): CapabilityDecision
    {
        return $this->decideMany($marketplaceKey, [$capabilityKey])[$capabilityKey];
    }

    /**
     * Recursive resolution with memoization — prerequisites resolve first
     * so a disabled dependency surfaces as DISABLED_MISSING_PREREQUISITE
     * on every dependent (one level of `missingRequirements` per decision:
     * the direct requirements that resolved disabled).
     *
     * @param array<string, CapabilityDecision> $memo
     */
    private function resolve(string $key, ActiveMarketplaceConfiguration $configuration, array &$memo): CapabilityDecision
    {
        if (isset($memo[$key])) {
            return $memo[$key];
        }

        if (! MarketplaceCapabilityRegistry::has($key)) {
            // MOM-07 (§10 "measure unknown capability lookups"): the
            // drift/telemetry warning — an unregistered key reaching a
            // live resolver is either drift between code generations or a
            // programming error; both want an operator's eye.
            log_message('warning', '[marketplace] unknown capability lookup: {key} (failing closed)', [
                'key'          => $key,
                'mode'         => $configuration->operatingMode->value,
                'config'       => $configuration->activeConfigVersion,
            ]);

            return $memo[$key] = new CapabilityDecision(
                $key,
                false,
                CapabilityDecision::UNKNOWN_CAPABILITY,
                $configuration->operatingMode,
                $configuration->activeConfigVersion,
            );
        }

        $capability = MarketplaceCapabilityRegistry::get($key);
        $mode       = $configuration->operatingMode;

        if (! $capability->allowsMode($mode)) {
            // The registry itself forbids this capability under the active
            // mode — the mode floor (no override can lift this).
            return $memo[$key] = new CapabilityDecision(
                $key,
                false,
                CapabilityDecision::DISABLED_BY_OPERATING_MODE,
                $mode,
                $configuration->activeConfigVersion,
            );
        }

        $override = $configuration->overrideFor($key);

        $enabled = $override !== null
            ? $override->enabled
            : $capability->defaultFor($mode);

        if (! $enabled) {
            // An approved override turned it off, or the registry default
            // for the mode is off — either way the effective state is
            // "off by configuration".
            return $memo[$key] = new CapabilityDecision(
                $key,
                false,
                CapabilityDecision::DISABLED_BY_CONFIGURATION,
                $mode,
                $configuration->activeConfigVersion,
            );
        }

        // Enabled by mode default or approved override — close the
        // prerequisite chain before confirming.
        $missing = [];

        foreach ($capability->requires as $requiredKey) {
            $prerequisite = $this->resolve($requiredKey, $configuration, $memo);

            if (! $prerequisite->enabled) {
                $missing[] = $requiredKey;
            }
        }

        if ($missing !== []) {
            return $memo[$key] = new CapabilityDecision(
                $key,
                false,
                CapabilityDecision::DISABLED_MISSING_PREREQUISITE,
                $mode,
                $configuration->activeConfigVersion,
                $missing,
            );
        }

        return $memo[$key] = new CapabilityDecision(
            $key,
            true,
            $override !== null
                ? CapabilityDecision::ENABLED_BY_APPROVED_OVERRIDE
                : CapabilityDecision::ENABLED_BY_MODE_DEFAULT,
            $mode,
            $configuration->activeConfigVersion,
        );
    }
}
