<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * D05-BUILD-01 (CNT-001): two racing CreateArticle commands for ONE
 * slug on the real MySQL engine — the UNIQUE(slug) anchor decides, and
 * the loser answers the TYPED DuplicateArticleSlug (both CI4
 * classification arms — the thrown DatabaseException and the silent
 * insert-false arm — never a raw 1062 nor a framework 500).
 *
 * ENV-GATED like the whole lane family.
 *
 * @covers CNT-001
 */
final class ArticleSlugRaceTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoRacingCreatesForOneSlugLandOneRowAndTheLoserIsTyped(): void
    {
        $userId = $this->insertUser('asr');

        $gate = $this->marker('article-slug-gate');
        @unlink($gate);

        $first  = $this->spawnChild('content-create-article', ['userId' => $userId, 'slug' => 'racing-slug', 'startGate' => $gate]);
        $second = $this->spawnChild('content-create-article', ['userId' => $userId, 'slug' => 'racing-slug', 'startGate' => $gate]);

        // The start gate: both children hold at the barrier until the
        // parent releases them together.
        touch($gate);

        $outFirst  = $this->awaitChild($first, 'first');
        $outSecond = $this->awaitChild($second, 'second');

        $this->assertTrue($outFirst['ok'] === true, 'first child failed: ' . json_encode($outFirst));
        $this->assertTrue($outSecond['ok'] === true, 'second child failed: ' . json_encode($outSecond));

        $stored = array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['stored'] === true);

        $this->assertCount(1, $stored, 'Exactly one create lands; the loser is the typed refusal: ' . json_encode([$outFirst, $outSecond]));

        $refused = array_values(array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['stored'] !== true))[0];

        $this->assertTrue(($refused['raced'] ?? false) === true, 'The loser answers the typed refusal, never a raw 1062 nor a 500: ' . json_encode($refused));
        $this->assertSame(\Modules\Content\Domain\Exceptions\DuplicateArticleSlug::class, $refused['class'] ?? null);

        $this->assertSame(1, $this->countRows('articles', ['slug' => 'racing-slug']), 'The UNIQUE anchor holds: one row.');
    }

    /**
     * $prefix + 23 (uniqid's max) ≤ 26 chars — the Shield username
     * VARCHAR(30) width (the PM1-REM-01 r1 lesson).
     */
    private function insertUser(string $prefix): int
    {
        db()->table('users')->insert([
            'username' => $prefix . '-' . substr(uniqid('', true), 0, 23),
        ]);

        return (int) db()->insertID();
    }
}
