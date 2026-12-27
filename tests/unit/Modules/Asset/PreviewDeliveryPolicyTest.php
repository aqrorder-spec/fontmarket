<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Domain\ValueObjects\PreviewDeliveryPolicy;
use Tests\Support\TestCase;

/**
 * S3-M07 (work order §5; AST-S3-09 delivery half): the preview
 * delivery policy — the CORS allowlist behavior (empty default denies
 * every cross-origin echo; configured origins echo exactly), the
 * immutable cache control, and the MIME fact.
 *
 * @covers S3-M07
 */
final class PreviewDeliveryPolicyTest extends TestCase
{
    public function testTheDefaultPolicyDeniesEveryCrossOriginEcho(): void
    {
        $policy = new PreviewDeliveryPolicy([]);

        self::assertFalse($policy->originAllowed('https://evil.example'));
        self::assertFalse($policy->originAllowed('https://storefront.example'));
        self::assertNull($policy->allowedOriginHeaderFor(null), 'No Origin header -> no CORS decision.');
    }

    public function testConfiguredOriginsEchoExactly(): void
    {
        $policy = new PreviewDeliveryPolicy(['https://storefront.example', 'https://alt.example']);

        self::assertTrue($policy->originAllowed('https://storefront.example'));
        self::assertTrue($policy->originAllowed('https://alt.example'));
        self::assertFalse($policy->originAllowed('https://evil.example'));
        self::assertFalse($policy->originAllowed('https://storefront.example.evil.io'));
    }

    public function testTheHeaderDecisionEchoesTheAllowedOrigin(): void
    {
        $policy = new PreviewDeliveryPolicy(['https://storefront.example']);

        self::assertSame(
            'https://storefront.example',
            $policy->allowedOriginHeaderFor('https://storefront.example'),
            'The ACAO header echoes the matched origin — never a wildcard by default.',
        );
        self::assertNull($policy->allowedOriginHeaderFor('https://evil.example'), 'A disallowed origin gets NO header.');
        self::assertNull($policy->allowedOriginHeaderFor(null), 'A no-Origin request gets NO header.');
    }

    public function testTheCacheAndMimeFactsAreThePolicy(): void
    {
        $policy = new PreviewDeliveryPolicy([]);

        self::assertSame('public, max-age=31536000, immutable', $policy->cacheControl, 'Immutable long cache for the content-addressed public derivative (work order §3.4).');
        self::assertSame('font/woff2', $policy->mimeType);
    }

    public function testFromEnvironmentParsesTheCommaSeparatedAllowlist(): void
    {
        $_ENV['ASSET.PREVIEW_CORS_ORIGINS'] = 'https://a.example, https://b.example';

        try {
            $policy = PreviewDeliveryPolicy::fromEnvironment();

            self::assertTrue($policy->originAllowed('https://a.example'));
            self::assertTrue($policy->originAllowed('https://b.example'));
            self::assertFalse($policy->originAllowed('https://c.example'));
        } finally {
            unset($_ENV['ASSET.PREVIEW_CORS_ORIGINS'], $_SERVER['ASSET.PREVIEW_CORS_ORIGINS']);
        }
    }

    public function testFromEnvironmentDefaultsToTheDenyAllPosture(): void
    {
        $policy = PreviewDeliveryPolicy::fromEnvironment();

        self::assertSame([], $policy->allowedOrigins, 'No configured origins -> the deny-all cross-origin posture.');
    }

    // ----------------------------------------------------------------
    // S3-M14 — the Vary: Origin merge
    // ----------------------------------------------------------------

    public function testTheVaryDirectiveCarriesOriginAloneWhenNoneExists(): void
    {
        $policy = new PreviewDeliveryPolicy([]);

        self::assertSame('Origin', $policy->varyWithOrigin(null), 'A fresh answer carries Vary: Origin.');
        self::assertSame('Origin', $policy->varyWithOrigin(''), 'An empty existing Vary collapses to Origin alone.');
    }

    public function testTheVaryMergeKeepsExistingValues(): void
    {
        $policy = new PreviewDeliveryPolicy([]);

        $merged = $policy->varyWithOrigin('Accept-Encoding');

        self::assertStringContainsString('Origin', $merged, 'The Origin dependency rides the answer.');
        self::assertStringContainsString('Accept-Encoding', $merged, 'The upstream Vary value survives the merge — never clobbered.');
    }

    public function testTheVaryMergeNeverDuplicates(): void
    {
        $policy = new PreviewDeliveryPolicy([]);

        self::assertSame('Origin, Accept-Encoding', $policy->varyWithOrigin('Origin, Accept-Encoding'), 'An existing Origin-dependent Vary is untouched — no duplicate directive.');
    }
}
