<?php

declare(strict_types=1);

/**
 * Minimal intl class polyfill for the static toolchain (D06-BUILD-01
 * session): the sandbox's static PHP 8.4.1 build carries no ext-intl,
 * while codeigniter4/framework's Time (used by the MigrationRunner during
 * the tests bootstrap) reads Locale::getDefault() and CI4 requires
 * ext-intl at install (composer --ignore-platform-req=ext-intl rides
 * the lock). CI's Ubuntu runner carries real ext-intl — this file is
 * ONLY a local-toolchain shim, never committed to runtime paths.
 *
 * It defines exactly the surface the framework's boot path touches:
 * Locale::getDefault(); the formatter classes stay undefined (the
 * LocaleFormatter lanes skip on their own — the recorded env-gate).
 */

if (!class_exists('Locale', false)) {
    final class Locale
    {
        public static string $default = 'en';

        public static function getDefault(): string
        {
            return self::$default;
        }

        public static function setDefault(string $locale): void
        {
            self::$default = $locale;
        }
    }
}
