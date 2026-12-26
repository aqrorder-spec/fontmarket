<?php

declare(strict_types=1);

namespace Common\Boot;

use Modules\Payment\Config\PaymentRules;

/**
 * FM-ST-12 fail-closed production email configuration guard (storefront
 * re-audit 2026-12-26, Batch D remainder): a placeholder sender identity
 * or an incomplete SMTP transport must never ship SILENTLY.
 *
 * `app/Config/Email.php` ships the RFC 2606 reserved placeholder
 * `no-reply@fontmarket.invalid` and the `smtp` protocol with blank
 * host/user/pass — the documented local/development posture. Under
 * CI_ENVIRONMENT=production the guard resolves the EFFECTIVE email
 * configuration and:
 *
 *   - a real sender domain + a complete SMTP transport  -> boot proceeds;
 *   - the reserved .invalid sender (or an empty sender), and/or a
 *     missing SMTPHost/SMTPUser/SMTPPass under protocol smtp WITHOUT the
 *     explicit owner acknowledgment env FONTMARKET_ACK_EMAIL_POSTURE
 *     -> RuntimeException: boot fails closed ("explicit deferral" is
 *     the only way past the gate);
 *   - the same violations WITH the acknowledgment -> boot proceeds and
 *     the deferral is logged LOUDLY (never silent), with the violation
 *     descriptions returned to the caller.
 *
 * The acknowledgment is a SEPARATE, INDEPENDENT owner decision from the
 * ERN-6 storage/scanner deferral (FONTMARKET_ACK_UNSAFE_POSTURE): an
 * owner who acknowledged the S3/AV posture deferral has NOT thereby
 * accepted a broken email posture. The payment posture remains the
 * non-acknowledgable gate of ProductionPostureGuard (ADR-0027) — this
 * class never touches it.
 *
 * Raw environment resolution ONLY ($_ENV/$_SERVER/getenv, never the CI4
 * env() helper): the guard runs at BOTH boot phases — the web pre_system
 * listener in app/Config/Events.php and the repo spark entry, which runs
 * it BEFORE system/Common.php loads. Config\Email (BaseConfig) cannot be
 * instantiated on the spark path (registrar discovery needs
 * service('locator')), so the shipped file defaults are carried as
 * mirrored constants — regression-locked against drift by
 * ProductionEmailConfigurationGuardTest::testShippedDefaultMirrorsMatchTheLiveConfigClass.
 * An ABSENT env key falls back to the shipped default; a PRESENT-BUT-BLANK
 * override stays blank (env.example's `email.SMTPHost =` line is an
 * explicit blank). Values are trimmed and unquoted exactly the way CI4's
 * BaseConfig::initEnvValue does.
 *
 * Violation text names FIELD NAMES ONLY — SMTPUser/SMTPPass are secrets
 * and their values are never echoed into messages or logs.
 *
 * The deliverability half of FM-ST-12 (SPF/DKIM/DMARC, envelope
 * alignment, bounce handling, provider rate limits, real delivery for
 * the five template families) is OWNER-SIDE evidence and stays outside
 * the code gate by design — the gate makes the placeholder impossible to
 * ship silently; the owner proves the real sender actually delivers.
 *
 * @covers FM-ST-12 (production email boot/configuration guard)
 */
final class ProductionEmailConfigurationGuard
{
    /** Owner-signed acknowledgment of the deferred production email posture. */
    public const ACK_ENV = 'FONTMARKET_ACK_EMAIL_POSTURE';

    /** Raw env keys (CI4 BaseConfig override names for Config\Email). */
    public const ENV_FROM_EMAIL = 'email.fromEmail';

    public const ENV_PROTOCOL = 'email.protocol';

    public const ENV_SMTP_HOST = 'email.SMTPHost';

    public const ENV_SMTP_USER = 'email.SMTPUser';

    public const ENV_SMTP_PASS = 'email.SMTPPass';

    /**
     * Shipped app/Config/Email.php defaults — the fallbacks for absent env
     * keys. Kept in sync by the drift-lock regression lane; the sync note
     * also lives on the config file's own docblock.
     */
    public const DEFAULT_FROM_EMAIL = 'no-reply@fontmarket.invalid';

    public const DEFAULT_PROTOCOL = 'smtp';

    public const DEFAULT_SMTP_HOST = '';

    public const DEFAULT_SMTP_USER = '';

    public const DEFAULT_SMTP_PASS = '';

    /**
     * Assert the production email posture.
     *
     * @param string|null $environment boot environment ('production' gates; anything else passes). Null = resolve the way CI4 Boot defineEnvironment does.
     *
     * @return list<string> violation descriptions (empty when the posture is safe; non-empty under an acknowledged deferral)
     *
     * @throws \RuntimeException when the email posture is unsafe under production WITHOUT the acknowledgment
     */
    public function assert(?string $environment = null): array
    {
        $environment ??= PaymentRules::bootEnvironment();

        if ($environment !== 'production') {
            return [];
        }

        $violations = $this->senderViolations();

        // The SMTP completeness check applies to the smtp protocol ONLY
        // (the shipped default); sendmail/mail transports need no SMTP
        // credentials and are out of this gate's contract.
        $protocol = strtolower($this->effective(self::ENV_PROTOCOL, self::DEFAULT_PROTOCOL));

        if ($protocol === 'smtp') {
            $violations = [...$violations, ...$this->smtpViolations()];
        }

        if ($violations === []) {
            return [];
        }

        if ($this->acknowledged()) {
            $message = sprintf(
                'FONTMARKET production email posture: DEFERRAL ACKNOWLEDGED via %s — the transactional email posture remains unsafe: %s',
                self::ACK_ENV,
                implode('; ', $violations),
            );

            // Both lanes write the deferral loudly; log_message only
            // exists after the framework's common functions load, so the
            // spark-entry path (pre-boot) falls back to error_log.
            if (function_exists('log_message')) {
                log_message('error', $message);
            } else {
                error_log($message);
            }

            return $violations;
        }

        throw new \RuntimeException(
            'FONTMARKET production email gate (FM-ST-12): refusing to boot — '
            . implode('; ', $violations)
            . '. Set a verified real sender domain and a complete mail transport (email.* configuration), or acknowledge the deferred email posture explicitly via '
            . self::ACK_ENV . '=1.',
        );
    }

    /**
     * The sender-identity check (protocol-independent): the .invalid TLD
     * is RFC 2606 reserved, and an empty sender is no identity at all.
     *
     * @return list<string>
     */
    private function senderViolations(): array
    {
        $fromEmail = $this->effective(self::ENV_FROM_EMAIL, self::DEFAULT_FROM_EMAIL);

        if ($fromEmail === '') {
            return ['email.fromEmail is empty — no sender identity configured for production'];
        }

        $host = $this->hostOf($fromEmail);

        if ($host === '') {
            return ['email.fromEmail has no host part — no sender identity configured for production'];
        }

        // The LAST host label equals 'invalid' (case-insensitive) = the
        // RFC 2606 reserved TLD: 'mail.invalid' and the bare 'invalid'
        // are both reserved; 'invalid.com' is a real domain (label 'com').
        $labels = explode('.', strtolower($host));

        if (end($labels) === 'invalid') {
            return [sprintf(
                'email.fromEmail host "%s" is the RFC 2606 reserved .invalid TLD — the placeholder sender is not a deliverable production identity; set a verified real sender domain',
                $host,
            )];
        }

        return [];
    }

    /**
     * The SMTP completeness check (protocol smtp only): the shipped
     * baseline is the authenticated relay (SMTPAuthMethod 'login'), so
     * host AND user AND pass must all be set. One combined violation
     * entry naming each blank FIELD (secret values are never echoed).
     *
     * @return list<string>
     */
    private function smtpViolations(): array
    {
        $missing = [];

        if ($this->effective(self::ENV_SMTP_HOST, self::DEFAULT_SMTP_HOST) === '') {
            $missing[] = self::ENV_SMTP_HOST . ' is blank';
        }

        if ($this->effective(self::ENV_SMTP_USER, self::DEFAULT_SMTP_USER) === '') {
            $missing[] = self::ENV_SMTP_USER . ' is blank';
        }

        if ($this->effective(self::ENV_SMTP_PASS, self::DEFAULT_SMTP_PASS) === '') {
            $missing[] = self::ENV_SMTP_PASS . ' is blank';
        }

        if ($missing === []) {
            return [];
        }

        return [sprintf(
            'SMTP transport incomplete under protocol smtp: %s — the shipped authenticated-relay baseline requires host+user+pass (email.SMTPHost/SMTPUser/SMTPPass)',
            implode(', ', $missing),
        )];
    }

    /**
     * Effective value: raw env precedence ($_ENV/$_SERVER/getenv — the
     * CI4 Boot defineEnvironment precedence), ABSENT key -> the shipped
     * file default, PRESENT value trimmed and unquoted exactly the way
     * BaseConfig::initEnvValue treats env overrides.
     */
    private function effective(string $key, string $fallback): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false || $value === null) {
            return $fallback;
        }

        return trim((string) $value, " \t\n\r\0\x0B'\"");
    }

    /**
     * Host part of an address (substring after the last '@').
     */
    private function hostOf(string $address): string
    {
        $position = strrpos($address, '@');

        if ($position === false || $position + 1 === strlen($address)) {
            return '';
        }

        return substr($address, $position + 1);
    }

    /**
     * Owner acknowledgment resolution — direct superglobal/process read
     * (NOT the CI4 env() helper): the guard also runs from the spark
     * entry BEFORE the framework's common functions are loaded.
     */
    private function acknowledged(): bool
    {
        $value = $_ENV[self::ACK_ENV] ?? $_SERVER[self::ACK_ENV] ?? getenv(self::ACK_ENV);

        if ($value === false || $value === null || $value === '') {
            return false;
        }

        if (! is_string($value)) {
            return (bool) $value;
        }

        $normalized = strtolower($value);

        return $normalized === '1' || $normalized === 'true' || $normalized === 'yes' || $normalized === 'on';
    }
}
