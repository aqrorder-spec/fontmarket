<?php

declare(strict_types=1);

namespace Tests\Unit\Common;

use Common\Boot\ProductionEmailConfigurationGuard;
use Tests\Support\TestCase;

/**
 * FM-ST-12 unit gate (storefront re-audit 2026-12-26, Batch D remainder):
 * the production email configuration guard fails closed — under
 * 'production' the reserved .invalid placeholder sender and/or an
 * incomplete SMTP transport refuse to boot UNLESS the owner acknowledges
 * the deferral via FONTMARKET_ACK_EMAIL_POSTURE=1; non-production
 * environments pass untouched, and a REAL sender with a complete SMTP
 * configuration boots clean.
 *
 * Both entry points (web pre_system + the spark CLI entry) invoke the
 * same guard::assert() — the ERN-6 ProductionPostureGuard wiring
 * precedent — so the verdict semantics are pinned here once.
 *
 * @covers FM-ST-12 (production email boot/configuration guard)
 */
final class ProductionEmailConfigurationGuardTest extends TestCase
{
    private const KEYS = [
        ProductionEmailConfigurationGuard::ENV_FROM_EMAIL,
        ProductionEmailConfigurationGuard::ENV_PROTOCOL,
        ProductionEmailConfigurationGuard::ENV_SMTP_HOST,
        ProductionEmailConfigurationGuard::ENV_SMTP_USER,
        ProductionEmailConfigurationGuard::ENV_SMTP_PASS,
        ProductionEmailConfigurationGuard::ACK_ENV,
    ];

    private ProductionEmailConfigurationGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();

        $this->guard = new ProductionEmailConfigurationGuard();

        self::clearEmailEnv();
    }

    protected function tearDown(): void
    {
        self::clearEmailEnv();

        parent::tearDown();
    }

    /**
     * Lane 1: the gate only inspects the production posture — development,
     * testing and staging pass untouched even with the placeholder sender
     * and a completely blank SMTP configuration in place.
     */
    public function testNonProductionEnvironmentsPassWithoutInspection(): void
    {
        foreach (['development', 'testing', 'staging'] as $environment) {
            self::assertSame([], $this->guard->assert($environment));
        }
    }

    /**
     * Lane 2: shipped defaults (no email.* env overrides) fail closed under
     * production — BOTH violation classes in one refusal naming the gate,
     * the .invalid placeholder, every blank SMTP field, and the ACK env.
     */
    public function testProductionWithShippedDefaultsFailsClosed(): void
    {
        try {
            $this->guard->assert('production');
            self::fail('The guard must refuse to boot production on the shipped placeholder email posture.');
        } catch (\RuntimeException $exception) {
            $message = $exception->getMessage();

            self::assertStringContainsString('production email gate (FM-ST-12)', $message);
            self::assertStringContainsString('.invalid', $message);
            self::assertStringContainsString(ProductionEmailConfigurationGuard::ENV_SMTP_HOST . ' is blank', $message);
            self::assertStringContainsString(ProductionEmailConfigurationGuard::ENV_SMTP_USER . ' is blank', $message);
            self::assertStringContainsString(ProductionEmailConfigurationGuard::ENV_SMTP_PASS . ' is blank', $message);
            self::assertStringContainsString(ProductionEmailConfigurationGuard::ACK_ENV, $message);
        }
    }

    /**
     * Lane 3: a REAL sender alone is not enough — a complete SMTP
     * configuration with the .invalid placeholder sender still refuses.
     */
    public function testProductionWithPlaceholderSenderOnlyFailsClosed(): void
    {
        self::stageSmtp('smtp.mailer.example', 'ops', 'secret-value');

        try {
            $this->guard->assert('production');
            self::fail('A reserved .invalid sender must refuse to boot production even with SMTP complete.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('.invalid', $exception->getMessage());
            self::assertStringNotContainsString('SMTP', $exception->getMessage(), 'SMTP is complete: only the sender violation must be reported.');
        }
    }

    /**
     * Lane 4: a real sender with an incomplete SMTP transport fails closed
     * naming exactly the blank fields — secret VALUES are never echoed.
     */
    public function testProductionWithRealSenderButIncompleteSmtpFailsClosed(): void
    {
        self::setEnv(ProductionEmailConfigurationGuard::ENV_FROM_EMAIL, 'ops@mailer.example');
        self::setEnv(ProductionEmailConfigurationGuard::ENV_SMTP_HOST, 'smtp.mailer.example');
        // SMTPUser + SMTPPass left absent -> shipped blank defaults.

        try {
            $this->guard->assert('production');
            self::fail('An incomplete SMTP transport must refuse to boot production.');
        } catch (\RuntimeException $exception) {
            $message = $exception->getMessage();

            self::assertStringContainsString(ProductionEmailConfigurationGuard::ENV_SMTP_USER . ' is blank', $message);
            self::assertStringContainsString(ProductionEmailConfigurationGuard::ENV_SMTP_PASS . ' is blank', $message);
            self::assertStringNotContainsString(ProductionEmailConfigurationGuard::ENV_SMTP_HOST . ' is blank', $message, 'The host is set: it must not be named among the blank fields.');
            self::assertStringNotContainsString('.invalid', $message, 'The sender is real: no placeholder violation may be reported.');
        }
    }

    /**
     * Lane 5: the all-clear posture — real sender domain + complete SMTP
     * (env overrides over the placeholder file defaults) boots clean.
     */
    public function testProductionWithRealSenderAndCompleteSmtpPassesClean(): void
    {
        self::setEnv(ProductionEmailConfigurationGuard::ENV_FROM_EMAIL, 'ops@mailer.example');
        self::stageSmtp('smtp.mailer.example', 'ops', 'secret-value');

        self::assertSame([], $this->guard->assert('production'));
    }

    /**
     * Lane 6: the SMTP completeness check applies to the smtp protocol
     * ONLY — a sendmail transport needs no SMTP credentials; the sender
     * identity check is protocol-independent.
     */
    public function testProtocolSendmailMakesSmtpFieldsIrrelevant(): void
    {
        self::setEnv(ProductionEmailConfigurationGuard::ENV_PROTOCOL, 'sendmail');
        self::setEnv(ProductionEmailConfigurationGuard::ENV_FROM_EMAIL, 'ops@mailer.example');

        self::assertSame([], $this->guard->assert('production'));

        // The placeholder is still caught under a non-smtp protocol.
        self::setEnv(ProductionEmailConfigurationGuard::ENV_FROM_EMAIL, 'no-reply@fontmarket.invalid');

        try {
            $this->guard->assert('production');
            self::fail('The placeholder sender must refuse to boot production regardless of the transport protocol.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('.invalid', $exception->getMessage());
        }
    }

    /**
     * Lane 7: the .invalid match is on the HOST part, suffix-exact and
     * case-insensitive — invalid.com is a REAL domain, never a violation.
     */
    public function testInvalidSuffixMatchingIsHostPartOnlyAndCaseInsensitive(): void
    {
        self::stageSmtp('smtp.mailer.example', 'ops', 'secret-value');

        // Case-insensitive reserved TLD still caught.
        self::setEnv(ProductionEmailConfigurationGuard::ENV_FROM_EMAIL, 'no-reply@FONTMARKET.INVALID');

        try {
            $this->guard->assert('production');
            self::fail('An uppercase .INVALID host is the same reserved placeholder.');
        } catch (\RuntimeException) {
            // expected
        }

        // A real domain whose LABEL is 'invalid' is NOT a violation.
        self::setEnv(ProductionEmailConfigurationGuard::ENV_FROM_EMAIL, 'ops@invalid.com');
        self::assertSame([], $this->guard->assert('production'));

        // A bare reserved host (no dot) still ends with .invalid.
        self::setEnv(ProductionEmailConfigurationGuard::ENV_FROM_EMAIL, 'ops@invalid');

        try {
            $this->guard->assert('production');
            self::fail('A bare .invalid host is the reserved placeholder.');
        } catch (\RuntimeException) {
            // expected
        }
    }

    /**
     * Lane 8: an explicitly blank sender override is its own violation —
     * production has NO sender identity at all.
     */
    public function testEmptyFromEmailOverrideFailsClosed(): void
    {
        self::setEnv(ProductionEmailConfigurationGuard::ENV_FROM_EMAIL, '');
        self::stageSmtp('smtp.mailer.example', 'ops', 'secret-value');

        try {
            $this->guard->assert('production');
            self::fail('A missing sender identity must refuse to boot production.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('no sender identity', $exception->getMessage());
        }
    }

    /**
     * Lane 9: env values quoted the CI4 DotEnv/BaseConfig way are honored
     * after unquoting — a quoted real sender is a REAL sender.
     */
    public function testQuotedEnvValuesAreUnquoted(): void
    {
        self::setEnv(ProductionEmailConfigurationGuard::ENV_FROM_EMAIL, "'ops@mailer.example'");
        self::stageSmtp('smtp.mailer.example', 'ops', 'secret-value');

        self::assertSame([], $this->guard->assert('production'));
    }

    /**
     * Lane 10: the acknowledgment values mirror the ERN-6 gate —
     * 1/true/yes/on acknowledge the deferral LOUDLY (violations returned,
     * never silent); 0/false/off/''/maybe do NOT acknowledge anything.
     */
    public function testAcknowledgmentSemantics(): void
    {
        foreach (['1', 'true', 'yes', 'on'] as $ack) {
            self::setEnv(ProductionEmailConfigurationGuard::ACK_ENV, $ack);

            $violations = $this->guard->assert('production');

            self::assertCount(2, $violations, sprintf('ack value "%s" must be honored as an acknowledged deferral.', $ack));
            self::assertStringContainsString('.invalid', implode(' ', $violations));
            self::assertStringContainsString(ProductionEmailConfigurationGuard::ENV_SMTP_HOST . ' is blank', implode(' ', $violations));
        }

        foreach (['0', 'false', 'off', '', 'maybe'] as $nonAck) {
            self::setEnv(ProductionEmailConfigurationGuard::ACK_ENV, $nonAck);

            try {
                $this->guard->assert('production');
                self::fail(sprintf('ack value "%s" must NOT be honored.', $nonAck));
            } catch (\RuntimeException) {
                // expected: unacknowledged unsafe email posture fails closed
            }
        }
    }

    /**
     * Lane 11: drift lock — the guard's shipped-default mirrors must equal
     * the LIVE app/Config/Email.php defaults, so the fallback contract can
     * never rot silently.
     */
    public function testShippedDefaultMirrorsMatchTheLiveConfigClass(): void
    {
        self::clearEmailEnv(); // defensive: read the untouched file defaults

        $config = new \Config\Email();

        self::assertSame($config->fromEmail, ProductionEmailConfigurationGuard::DEFAULT_FROM_EMAIL);
        self::assertSame($config->protocol, ProductionEmailConfigurationGuard::DEFAULT_PROTOCOL);
        self::assertSame($config->SMTPHost, ProductionEmailConfigurationGuard::DEFAULT_SMTP_HOST);
        self::assertSame($config->SMTPUser, ProductionEmailConfigurationGuard::DEFAULT_SMTP_USER);
        self::assertSame($config->SMTPPass, ProductionEmailConfigurationGuard::DEFAULT_SMTP_PASS);
    }

    /**
     * Lane 12: default-environment resolution — the spark entry calls
     * assert() with NO argument; the environment resolves exactly the way
     * PaymentRules::bootEnvironment() does (superglobals -> process env ->
     * production default).
     */
    public function testDefaultEnvironmentResolutionMatchesBootPrecedence(): void
    {
        $priorEnv = $_ENV['CI_ENVIRONMENT'] ?? null;
        $priorServer = $_SERVER['CI_ENVIRONMENT'] ?? null;
        $priorProcess = getenv('CI_ENVIRONMENT') ?: null;

        try {
            // Production via the boot-precedence resolution (no argument).
            $_ENV['CI_ENVIRONMENT'] = 'production';
            putenv('CI_ENVIRONMENT=production');

            try {
                $this->guard->assert();
                self::fail('A null environment must resolve to production here and refuse the placeholder posture.');
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('production email gate (FM-ST-12)', $exception->getMessage());
            }

            // Non-production via the same resolution passes untouched.
            $_ENV['CI_ENVIRONMENT'] = 'development';
            putenv('CI_ENVIRONMENT=development');

            self::assertSame([], $this->guard->assert());
        } finally {
            if ($priorEnv === null) {
                unset($_ENV['CI_ENVIRONMENT']);
            } else {
                $_ENV['CI_ENVIRONMENT'] = $priorEnv;
            }

            if ($priorServer === null) {
                unset($_SERVER['CI_ENVIRONMENT']);
            } else {
                $_SERVER['CI_ENVIRONMENT'] = $priorServer;
            }

            if ($priorProcess === null) {
                putenv('CI_ENVIRONMENT');
            } else {
                putenv('CI_ENVIRONMENT=' . $priorProcess);
            }
        }
    }

    /**
     * Stage the full SMTP trio (host/user/pass).
     */
    private static function stageSmtp(string $host, string $user, string $pass): void
    {
        self::setEnv(ProductionEmailConfigurationGuard::ENV_SMTP_HOST, $host);
        self::setEnv(ProductionEmailConfigurationGuard::ENV_SMTP_USER, $user);
        self::setEnv(ProductionEmailConfigurationGuard::ENV_SMTP_PASS, $pass);
    }

    private static function setEnv(string $key, string $value): void
    {
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key . '=' . $value);
    }

    private static function clearEmailEnv(): void
    {
        foreach (self::KEYS as $key) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }
    }
}
