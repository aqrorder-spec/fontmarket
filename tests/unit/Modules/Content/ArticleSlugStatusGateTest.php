<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Content;

use Modules\Content\Domain\ArticleSlug;
use Modules\Content\Domain\ArticleStatus;
use Modules\Content\Domain\Entities\Article;
use Modules\Content\Domain\Exceptions\InvalidArticleState;
use PHPUnit\Framework\TestCase;

/**
 * D05-BUILD-01 (CNT-001): the slug rule, the lifecycle transitions, and
 * the deterministic visibility gate's own arithmetic (the read side
 * resolves status='published' AND published_at <= NOW()).
 *
 * @covers CNT-001
 */
final class ArticleSlugStatusGateTest extends TestCase
{
    /** @return list<list{string, string}> */
    public static function slugProvider(): array
    {
        return [
            ['hello', 'hello'],
            ['hello-world', 'hello-world'],
            ['a-1-b-2', 'a-1-b-2'],
            ['  padded  ', 'padded'],
            ['Hello World', 'hello-world'],
            ['UPPER', 'upper'],
            ['multiple   spaces', 'multiple-spaces'],
        ];
    }

    /**
     * @dataProvider slugProvider
     */
    public function testNormalize(string $raw, string $normalized): void
    {
        $this->assertSame($normalized, ArticleSlug::normalize($raw));
    }

    /** @return list<list{string}> */
    public static function invalidSlugProvider(): array
    {
        return [
            [''],
            ['--'],
            ['-leading'],
            ['trailing-'],
            ['double--hyphen'],
            ['under_score'],
            ['dot.separated'],
            ['sp ace'],
            ['über'],
            [str_repeat('a', 192)],
            ['@#$'],
        ];
    }

    /**
     * @dataProvider invalidSlugProvider
     */
    public function testInvalidSlugsAreRefusedTyped(string $invalid): void
    {
        $this->expectException(InvalidArticleState::class);
        ArticleSlug::assertValid($invalid);
    }

    /** @return list<list{string, string}> */
    public static function transitionProvider(): array
    {
        return [
            ['draft', 'published'],
            ['published', 'unpublished'],
            ['unpublished', 'published'],
        ];
    }

    /**
     * @dataProvider transitionProvider
     */
    public function testAllowedTransitions(string $from, string $to): void
    {
        $this->assertContains($to, ArticleStatus::TRANSITIONS[$from]);
    }

    /** @return list<list{string, string}> */
    public static function refusedTransitionProvider(): array
    {
        return [
            ['draft', 'draft'],
            ['draft', 'unpublished'],
            ['published', 'published'],
        ];
    }

    /**
     * @dataProvider refusedTransitionProvider
     */
    public function testRefusedTransitions(string $from, string $to): void
    {
        $this->assertNotContains($to, ArticleStatus::TRANSITIONS[$from]);
    }

    /**
     * The deterministic CNT-001 gate — visibleAt() is the entity-side
     * mirror of the repository's status='published' AND
     * published_at <= NOW() WHERE.
     */
    public function testTheVisibilityGateIsDeterministic(): void
    {
        $published = new Article(
            'x',
            'X',
            '<p>x</p>',
            'published',
            '2027-01-02 10:00:00',
            null,
            1,
            '2027-01-02 09:00:00',
            '2027-01-02 09:00:00',
        );

        $this->assertTrue($published->visibleAt('2027-01-02 10:00:00'), 'The exact publication moment is visible (<=).');
        $this->assertTrue($published->visibleAt('2027-01-02 11:00:00'), 'After the moment is visible.');
        $this->assertFalse($published->visibleAt('2027-01-02 09:59:59'), 'One second before the moment is NOT visible (a scheduled publish).');

        $future = new Article(
            'y',
            'Y',
            '<p>y</p>',
            'published',
            '2099-01-01 00:00:00',
            null,
            1,
            '2027-01-02 09:00:00',
            '2027-01-02 09:00:00',
        );

        $this->assertFalse($future->visibleAt('2027-01-02 12:00:00'), 'A future-dated published row is invisible until its moment.');

        $unpublished = new Article(
            'z',
            'Z',
            '<p>z</p>',
            'unpublished',
            '2027-01-02 10:00:00',
            null,
            1,
            '2027-01-02 09:00:00',
            '2027-01-02 09:00:00',
        );

        $this->assertFalse($unpublished->visibleAt('2027-01-03 00:00:00'), 'Unpublished is invisible regardless of published_at.');

        $draft = new Article(
            'w',
            'W',
            '<p>w</p>',
            'draft',
            null,
            null,
            1,
            '2027-01-02 09:00:00',
            '2027-01-02 09:00:00',
        );

        $this->assertFalse($draft->visibleAt('2027-01-03 00:00:00'), 'A draft (published_at NULL) is invisible.');
    }
}
