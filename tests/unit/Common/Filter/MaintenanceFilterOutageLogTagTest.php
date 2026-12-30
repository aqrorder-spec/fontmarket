<?php

declare(strict_types=1);

namespace Tests\Unit\Common\Filter;

use Common\Filter\MaintenanceFilter;
use Modules\Settings\Application\Contracts\SettingsServiceInterface;
use Modules\Settings\Config\Services as SettingsServices;
use ReflectionProperty;
use Tests\Support\TestCase;

/**
 * PM7-REM-01 (PM-AUD-07 PM7-SET-01): the MaintenanceFilter outage arm's
 * log line must carry the well-formed '[maintenance]' tag — the corrupted
 * 'aintenance]' tag (the lost leading '[m') broke log forensics on the
 * exact lane an operator greps during a settings outage.
 *
 * The outage arm is exercised by injecting a throwing settings service
 * through the module registrar's shared seam (the filter resolves
 * SettingsServices::settingsService()), invoking the private
 * maintenanceMode(), and reading the ACTUAL log line the framework wrote.
 *
 * @covers \Common\Filter\MaintenanceFilter (the outage log lane)
 */
final class MaintenanceFilterOutageLogTagTest extends TestCase
{
    public function testTheOutageLogLineCarriesTheWellFormedMaintenanceTag(): void
    {
        $logFile = WRITEPATH . 'logs/log-' . date('Y-m-d') . '.log';

        if (is_file($logFile)) {
            @unlink($logFile); // observe only the lines this lane writes
        }

        $prop = new ReflectionProperty(SettingsServices::class, 'shared');
        $prop->setAccessible(true);
        $shared = $prop->getValue() ?: [];
        $shared['settingsService'] = $this->throwingSettingsService();
        $prop->setValue(null, $shared);

        try {
            $filter = new MaintenanceFilter();
            $mode   = (new \ReflectionMethod($filter, 'maintenanceMode'))->invoke($filter);
        } finally {
            // NEVER poison later lanes: the injected service leaves the
            // shared seam in tearDown (the PM4 lesson-6 class).
            $shared = $prop->getValue() ?: [];
            unset($shared['settingsService']);
            $prop->setValue(null, $shared);
        }

        // SET-001's degrade posture: an outage never turns maintenance ON.
        self::assertFalse($mode);

        $written = is_file($logFile) ? (string) file_get_contents($logFile) : '';

        self::assertStringContainsString(
            '--> [maintenance] settings read failed; maintenance mode stays off:',
            $written,
            "the outage log line must carry the well-formed '[maintenance]' tag",
        );
    }

    private function throwingSettingsService(): SettingsServiceInterface
    {
        return new class () implements SettingsServiceInterface {
            public function siteName(): string
            {
                throw new \RuntimeException('pm7-rem-01 outage lane');
            }

            public function platformFeePercent(): ?float
            {
                return null;
            }

            public function downloadAttemptLimit(): int
            {
                return 0;
            }

            public function downloadUrlTtlSeconds(): int
            {
                return 300;
            }

            public function activePaymentProviders(): array
            {
                return [];
            }

            public function maintenanceMode(): bool
            {
                throw new \RuntimeException('pm7-rem-01 outage lane');
            }

            public function defaultCurrency(): string
            {
                return 'USD';
            }

            public function update(\Common\Authorization\ActorContext $actor, string $key, mixed $value, string $reason): void
            {
                throw new \RuntimeException('pm7-rem-01 outage lane');
            }

            public function typedCurrent(string $key): mixed
            {
                return null;
            }
        };
    }
}
