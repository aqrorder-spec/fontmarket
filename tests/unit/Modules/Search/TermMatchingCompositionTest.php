<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Search;

use Modules\Search\Domain\ValueObjects\SearchTerm;
use Modules\Search\Infrastructure\Adapters\MySqlFulltextSearchAdapter;
use Modules\Search\Infrastructure\Repositories\PublishedProductProjection;
use Tests\Support\Search\FakeBuilder;
use Tests\Support\TestCase;

/**
 * Adapter term-matching composition (SRC-001/SRC-005) with the recording
 * FakeBuilder: the MySQL FULLTEXT branch composes MATCH...AGAINST over the
 * Catalog FULLTEXT column set with a connection-escaped literal (never raw
 * user input) OR an escaped tag-name EXISTS match, and the non-MySQL LIKE
 * fallback composes a grouped OR over the same columns plus the tag match.
 * No SQL executes.
 *
 * @covers SRC-001 SRC-005
 */
final class TermMatchingCompositionTest extends TestCase
{
    private MySqlFulltextSearchAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        // SQLite test connection: escape() quotes literals the same way
        // the MySQL connection does at the owner gate.
        $this->adapter = new MySqlFulltextSearchAdapter(
            db(),
            new PublishedProductProjection(db()),
        );
    }

    public function testFulltextBranchComposesMatchAgainstOverTheIndexedColumns(): void
    {
        $callable = $this->adapter->fulltextTermMatching(SearchTerm::fromUserInput('Grotesk'));
        $builder  = new FakeBuilder();

        $callable($builder);

        $selects = $builder->callsFor('select');

        $this->assertCount(1, $selects);
        $this->assertStringContainsString('MATCH(', (string) $selects[0]['args'][0]);
        $this->assertStringContainsString('AS relevance_score', (string) $selects[0]['args'][0]);

        foreach (PublishedProductProjection::fulltextColumns() as $column) {
            $this->assertStringContainsString($column, (string) $selects[0]['args'][0]);
        }

        $wheres = $builder->callsFor('where');

        $this->assertCount(1, $wheres);
        $this->assertStringContainsString('AGAINST', (string) $wheres[0]['args'][0]);
        $this->assertStringContainsString('IN NATURAL LANGUAGE MODE', (string) $wheres[0]['args'][0]);
    }

    public function testFulltextTermLiteralIsEscapedNeverRaw(): void
    {
        $term     = SearchTerm::fromUserInput('O\'Brien "quoted"');
        $callable = $this->adapter->fulltextTermMatching($term);
        $builder  = new FakeBuilder();

        $callable($builder);

        $matchExpression = (string) $builder->callsFor('where')[0]['args'][0];

        // The raw term must never land unquoted in the SQL text — only the
        // connection-escaped literal (quoted by the driver) may appear.
        $this->assertStringNotContainsString('AGAINST (O\'Brien', $matchExpression);
        $this->assertStringStartsWith('MATCH(', $matchExpression);
    }

    public function testTagSearchComposesEscapedExistsBranchInBothBranches(): void
    {
        $fulltext = $this->adapter->fulltextTermMatching(SearchTerm::fromUserInput('editorial'));
        $like     = $this->adapter->likeTermMatching(SearchTerm::fromUserInput('editorial'));

        $fulltextBuilder = new FakeBuilder();
        $likeBuilder     = new FakeBuilder();

        $fulltext($fulltextBuilder);
        $like($likeBuilder);

        $fulltextOrWheres = $fulltextBuilder->callsFor('orWhere');
        $likeOrWheres = $likeBuilder->callsFor('orWhere');

        self::assertCount(2, $fulltextOrWheres);
        self::assertCount(1, $likeOrWheres);

        foreach ([$fulltextOrWheres[count($fulltextOrWheres) - 1], $likeOrWheres[0]] as $tagCall) {
            $tagExpression = (string) $tagCall['args'][0];

            $this->assertStringContainsString('EXISTS', $tagExpression);
            $this->assertStringContainsString('product_tag_map ptm', $tagExpression);
            $this->assertStringContainsString('tags t', $tagExpression);
            $this->assertStringContainsString('t.name LIKE', $tagExpression);
            $this->assertStringNotContainsString("LIKE %editorial", $tagExpression, 'Pattern must be a quoted, escaped literal.');
            $this->assertStringNotContainsString('LIKE editoria', $tagExpression);
        }

        // Grouped OR semantics in both branches.
        $this->assertCount(1, $fulltextBuilder->callsFor('groupStart'));
        $this->assertCount(1, $fulltextBuilder->callsFor('groupEnd'));
        $this->assertCount(1, $likeBuilder->callsFor('groupStart'));
        $this->assertCount(1, $likeBuilder->callsFor('groupEnd'));
    }

    public function testLikeFallbackBranchComposesGroupedOrOverTheSameColumns(): void
    {
        $callable = $this->adapter->likeTermMatching(SearchTerm::fromUserInput('grotesk'));
        $builder  = new FakeBuilder();

        $callable($builder);

        $likes = array_map(
            static fn (array $call): mixed => $call['args'][0],
            array_merge($builder->callsFor('like'), $builder->callsFor('orLike')),
        );

        $this->assertSame(PublishedProductProjection::termLikeColumns(), $likes);
    }

    public function testSearchableColumnSetCoversThePrdSearchSurface(): void
    {
        // Product name + selected descriptions — the products FULLTEXT
        // index (migration 2026-12-18-0200). Family/foundry (creator
        // identity, SRC-001) are covered by the joined font_families
        // columns in termLikeColumns() and the adapter's explicit
        // family-identity OR branch; tags by the EXISTS branch.
        $this->assertSame(
            [
                'products.display_name',
                'products.short_description',
                'products.full_description',
            ],
            PublishedProductProjection::fulltextColumns(),
        );

        $this->assertSame(
            [
                'products.display_name',
                'products.short_description',
                'products.full_description',
                'font_families.family_name',
                'font_families.foundry',
            ],
            PublishedProductProjection::termLikeColumns(),
        );
    }
}
