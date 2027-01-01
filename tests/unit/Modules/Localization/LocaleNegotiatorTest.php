<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Localization;

use Modules\Localization\Domain\Locale\LocaleNegotiator;
use PHPUnit\Framework\TestCase;

/**
 * D06-BUILD-01 (DEC-023): Accept-Language negotiation over the closed
 * {id, en} set — deterministic resolve-then-fallback-to-en.
 *
 * @covers DEC-023
 */
final class LocaleNegotiatorTest extends TestCase
{
    private LocaleNegotiator $negotiator;

    protected function setUp(): void
    {
        $this->negotiator = new LocaleNegotiator();
    }

    /** @return list<list{string, string}> */
    public static function negotiationProvider(): array
    {
        return [
            ['id', 'id'],
            ['en', 'en'],
            ['en-US', 'en'],
            ['id-ID,id;q=0.9,en;q=0.8', 'id'],
            ['en;q=0.4,id;q=0.9', 'id'],
            ['fr,de;q=0.9', 'en'],              // nothing supported → fallback
            ['', 'en'],
            ['*', 'en'],
            ['id;q=0', 'en'],                   // q=0 excludes id → fallback
            ['id;q=0.3,en;q=0.3', 'id'],        // tie: earliest position wins
            ['ID', 'id'],                       // case-insensitive
            ['id-ID,en;q=0.9,en-US;q=0.8', 'id'],
        ];
    }

    /** @dataProvider negotiationProvider */
    public function testNegotiationIsDeterministic(string $header, string $expected): void
    {
        $this->assertSame($expected, $this->negotiator->negotiate($header));
    }

    public function testEveryLaneIsDeterministicAcrossRepeats(): void
    {
        // usort ties must be stable — the same header resolves the same
        // locale on every call (no ordering flake).
        foreach (['id;q=0.5,en;q=0.5', 'en, id', 'id-ID;q=0.9, en-US;q=0.9'] as $header) {
            $first = $this->negotiator->negotiate($header);

            for ($i = 0; $i < 5; $i++) {
                $this->assertSame($first, $this->negotiator->negotiate($header), $header);
            }
        }
    }
}
