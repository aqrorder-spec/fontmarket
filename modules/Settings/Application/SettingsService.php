<?php

declare(strict_types=1);

namespace Modules\Settings\Application;

use Common\Contracts\AuditWriterInterface;
use Modules\Settings\Application\Contracts\SettingStoreInterface;
use Modules\Settings\Application\Contracts\SettingsServiceInterface;
use Modules\Settings\Config\SettingsCatalog;
use Modules\Settings\Domain\Entities\SettingDefinition;
use Modules\Settings\Domain\Exceptions\InvalidSettingValue;
use Modules\Settings\Domain\Exceptions\SettingKeyNotFound;

/**
 * Typed runtime-settings service (PRD §13.2, REA-MAP §3 module 18).
 *
 * CACHE POSTURE (documented simple): every accessor READS THROUGH the
 * SettingStore on each call — there is NO in-memory cache anywhere in this
 * module, so any persisted change (also by other processes) is visible on
 * the next call. Deliberate posture; introducing caching is a later
 * upgrade documented in Services.php, not here.
 *
 * Updates validate against SettingsCatalog (the domain floor is the
 * AUTHORITATIVE validation — the CI4 rules on the controller are shape-only)
 * and are AUDITED through service('auditWriter') with SAFE old/new values
 * plus actor and reason (PRD §13.2 last bullet: actor, old/new, timestamp,
 * alasan). Timestamps are stamped by the Admin audit row itself. All values
 * are non-secret business values by module rule (PRD §13.1).
 */
final class SettingsService implements SettingsServiceInterface
{
    public function __construct(
        private readonly SettingStoreInterface $store,
        private readonly ?AuditWriterInterface $auditWriter = null,
    ) {
    }

    // ----------------------------------------------------------------
    // Typed accessors (PRD §13.2 rows; read-through, no cache)
    // ----------------------------------------------------------------

    public function siteName(): string
    {
        return (string) $this->typedCurrent('siteName');
    }

    public function platformFeePercent(): ?float
    {
        $current = $this->typedCurrent('platformFeePercent');

        return $current === null ? null : (float) $current;
    }

    public function downloadAttemptLimit(): int
    {
        return (int) $this->typedCurrent('downloadAttemptLimit');
    }

    public function downloadUrlTtlSeconds(): int
    {
        return (int) $this->typedCurrent('downloadUrlTtlSeconds');
    }

    /**
     * @return list<string>
     */
    public function activePaymentProviders(): array
    {
        return array_values((array) $this->typedCurrent('activePaymentProviders'));
    }

    public function maintenanceMode(): bool
    {
        return (bool) $this->typedCurrent('maintenanceMode');
    }

    public function defaultCurrency(): string
    {
        return (string) $this->typedCurrent('defaultCurrency');
    }

    // ----------------------------------------------------------------
    // Audited updates
    // ----------------------------------------------------------------

    public function update(string $key, mixed $value, int $actorId, string $reason): void
    {
        $definition = SettingsCatalog::definition($key); // SettingKeyNotFound

        $reason = trim($reason);

        if ($reason === '') {
            throw InvalidSettingValue::forKey($key, 'an audit reason (alasan) is required for every change');
        }

        $normalized = $this->normalize($definition, $value); // InvalidSettingValue
        $old        = $this->typedCurrent($key);

        $this->store->set($definition->qualifiedKey(), $normalized);

        $this->auditWriter()->record(
            'settings.updated',
            'marketplace_setting',
            $definition->qualifiedKey(),
            [
                'actor_id'  => $actorId,
                'reason'    => $reason,
                'old_value' => $this->safeAuditValue($old),
                'new_value' => $this->safeAuditValue($normalized),
            ],
        );
    }

    public function typedCurrent(string $key): mixed
    {
        $definition = SettingsCatalog::definition($key); // SettingKeyNotFound

        $raw = $this->readRaw($definition);

        return $this->coerceStored($definition, $raw);
    }

    // ----------------------------------------------------------------
    // Internals
    // ----------------------------------------------------------------

    private function readRaw(SettingDefinition $definition): mixed
    {
        if (! $this->store->has($definition->qualifiedKey())) {
            return $definition->default;
        }

        return $this->store->get($definition->qualifiedKey());
    }

    /**
     * Coerce a stored (already normalized) representation to its declared
     * typed runtime shape. Defensive casts only — writers normalize.
     */
    private function coerceStored(SettingDefinition $definition, mixed $raw): mixed
    {
        return match ($definition->type) {
            SettingDefinition::TYPE_DECIMAL => $raw === null ? null : (float) $raw,
            SettingDefinition::TYPE_INT      => (int) $raw,
            SettingDefinition::TYPE_BOOL    => (bool) $raw,
            SettingDefinition::TYPE_ARRAY    => array_values((array) $raw),
            default                         => (string) $raw,
        };
    }

    /**
     * Validate + normalize a raw (form) value to the canonical stored
     * representation per catalog type/rules. Authoritative domain floor.
     */
    private function normalize(SettingDefinition $definition, mixed $value): mixed
    {
        return match ($definition->type) {
            SettingDefinition::TYPE_STRING  => $this->normalizeString($definition, $value),
            SettingDefinition::TYPE_DECIMAL => $this->normalizeDecimal($definition, $value),
            SettingDefinition::TYPE_INT    => $this->normalizeInt($definition, $value),
            SettingDefinition::TYPE_BOOL   => $this->normalizeBool($definition, $value),
            SettingDefinition::TYPE_ARRAY  => $this->normalizeArray($definition, $value),
            default                        => throw InvalidSettingValue::forKey(
                $definition->key,
                sprintf('unsupported catalog type "%s"', $definition->type)
            ),
        };
    }

    private function normalizeString(SettingDefinition $definition, mixed $value): string
    {
        if (is_array($value) || $value === null) {
            throw InvalidSettingValue::forKey($definition->key, 'a string is required');
        }

        $string = trim((string) $value);

        if ($string === '') {
            throw InvalidSettingValue::forKey($definition->key, 'must not be empty');
        }

        if ($definition->maxLength !== null && mb_strlen($string) > $definition->maxLength) {
            throw InvalidSettingValue::forKey(
                $definition->key,
                sprintf('longer than %d characters', $definition->maxLength)
            );
        }

        if ($definition->allowList !== null) {
            $candidate = strtoupper($string);

            if (! in_array($candidate, $definition->allowList, true)) {
                throw InvalidSettingValue::forKey(
                    $definition->key,
                    sprintf('must be one of [%s]', implode(', ', $definition->allowList))
                );
            }

            return $candidate;
        }

        return $string;
    }

    /**
     * Decimal percent stored as a canonical 2-dp string; empty/null = off
     * (null, TBD DEC-010).
     */
    private function normalizeDecimal(SettingDefinition $definition, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value) || ! is_numeric($value)) {
            throw InvalidSettingValue::forKey($definition->key, 'a decimal number is required');
        }

        $number = (float) $value;

        if (! is_finite($number)) {
            throw InvalidSettingValue::forKey($definition->key, 'must be a finite number');
        }

        if ($definition->min !== null && $number < (float) $definition->min) {
            throw InvalidSettingValue::forKey($definition->key, sprintf('below the minimum of %d', $definition->min));
        }

        if ($definition->max !== null && $number > (float) $definition->max) {
            throw InvalidSettingValue::forKey($definition->key, sprintf('above the maximum of %d', $definition->max));
        }

        return sprintf('%.2F', $number);
    }

    private function normalizeInt(SettingDefinition $definition, mixed $value): int
    {
        if (is_bool($value) || $value === null || $value === '' || ! is_numeric($value)) {
            throw InvalidSettingValue::forKey($definition->key, 'a whole number is required');
        }

        $number = (float) $value;

        if (floor($number) !== $number) {
            throw InvalidSettingValue::forKey($definition->key, 'must be a whole number (no fraction)');
        }

        $int = (int) $number;

        if ($definition->min !== null && $int < $definition->min) {
            throw InvalidSettingValue::forKey($definition->key, sprintf('below the minimum of %d', $definition->min));
        }

        if ($definition->max !== null && $int > $definition->max) {
            throw InvalidSettingValue::forKey($definition->key, sprintf('above the maximum of %d', $definition->max));
        }

        return $int;
    }

    private function normalizeBool(SettingDefinition $definition, mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }

        if (is_string($value)) {
            return match (strtolower($value)) {
                '1', 'true', 'on', 'yes'  => true,
                '0', 'false', 'off', 'no' => false,
                default                   => throw InvalidSettingValue::forKey($definition->key, 'a boolean (0/1) is required'),
            };
        }

        throw InvalidSettingValue::forKey($definition->key, 'a boolean (0/1) is required');
    }

    /**
     * Provider allow-list: array of ids, or the form's comma-separated
     * string. Stored as list<string> (vendor settings serialize it).
     *
     * @return list<string>
     */
    private function normalizeArray(SettingDefinition $definition, mixed $value): array
    {
        if (is_string($value)) {
            $items = $value === '' ? [] : explode(',', $value);
        } elseif (is_array($value)) {
            $items = $value;
        } else {
            throw InvalidSettingValue::forKey($definition->key, 'a list of provider ids is required');
        }

        $ids = [];

        foreach ($items as $item) {
            if (! is_string($item)) {
                throw InvalidSettingValue::forKey($definition->key, 'provider ids must be strings');
            }

            $id = trim((string) $item);

            if ($id === '') {
                throw InvalidSettingValue::forKey($definition->key, 'empty provider id given');
            }

            if (strlen($id) > 64) {
                throw InvalidSettingValue::forKey($definition->key, 'provider id longer than 64 characters');
            }

            if (in_array($id, $ids, true)) {
                throw InvalidSettingValue::forKey($definition->key, sprintf('duplicate provider id "%s"', $id));
            }

            $ids[] = $id;
        }

        if ($ids === []) {
            throw InvalidSettingValue::forKey($definition->key, 'at least one provider id is required');
        }

        return $ids;
    }

    /**
     * SAFE audit representation of a setting value (non-secret business
     * values only — PRD §13.1/§14.1 L6; scalars or lists of scalars).
     */
    private function safeAuditValue(mixed $value): string|int|float|bool|null|array
    {
        return $value;
    }

    /**
     * Audit writer seam: injected writer wins (tests), otherwise the shared
     * container binding (Admin module writer; NullAuditWriter until it
     * lands — ADR-0012).
     */
    private function auditWriter(): AuditWriterInterface
    {
        return $this->auditWriter ?? service('auditWriter');
    }
}
