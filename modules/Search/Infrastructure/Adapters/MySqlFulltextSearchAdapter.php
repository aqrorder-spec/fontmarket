<?php

declare(strict_types=1);

namespace Modules\Search\Infrastructure\Adapters;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\ConnectionInterface;
use Common\Pagination\PageResult;
use Modules\Search\Domain\Contracts\SearchAdapterInterface;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Modules\Search\Domain\ValueObjects\SearchTerm;
use Modules\Search\Infrastructure\Repositories\PublishedProductProjection;

/**
 * MVP search adapter: MySQL FULLTEXT over the Catalog projection
 * (SRC-001; ADR-0009; DEC-018 default).
 *
 * Platform branches:
 *  - MySQL (MySQLi driver): MATCH ... AGAINST in NATURAL LANGUAGE MODE over
 *    exactly the columns the Catalog FULLTEXT index covers, plus a
 *    relevance_score expression for the relevance sort (ORDER BY alias).
 *  - non-MySQL platforms (e.g. the SQLite test connection): LIKE fallback
 *    over the same text columns (CI4 example-pattern style), no relevance
 *    score — the relevance sort deterministically falls back to newest.
 *
 * Tag text search (SRC-001 "by ... tag") cannot live in the products
 * FULLTEXT index (tags are m2m rows in product_tag_map/tags), so BOTH
 * branches OR in an EXISTS ... LIKE subquery over tag names. The joined
 * font_families identity columns (family_name, foundry) get the same
 * treatment — SRC-001 "by ... creator/foundry" — because the Catalog
 * FULLTEXT index covers products(display_name, short_description,
 * full_description) only (reconciled against migration 0200).
 *
 * All literals embedded into raw expressions go through
 * ConnectionInterface::escape() (injection-safe; the term is additionally
 * length-bounded + control-stripped by SearchTerm).
 *
 * refreshProjection() is the documented no-op marker for the MVP live-table
 * projection (subscriptions live in Config/Services.php).
 *
 * @covers SRC-001 SRC-005
 */
final class MySqlFulltextSearchAdapter implements SearchAdapterInterface
{
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly PublishedProductProjection $projection,
    ) {
    }

    /**
     * @return PageResult<array<string, mixed>>
     */
    public function search(SearchCriteria $criteria): PageResult
    {
        $term = $criteria->term();

        if ($term === null) {
            // Filter-only listing: no term predicate, deterministic order.
            return $this->projection->searchRows($criteria);
        }

        if ($this->isMySql()) {
            return $this->projection->searchRows(
                $criteria,
                $this->fulltextTermMatching($term),
                $criteria->page()->sort === SearchCriteria::SORT_RELEVANCE,
            );
        }

        // Non-MySQL platform (SQLite test connection, Postgres, ...):
        // LIKE fallback branch — same searchable columns, bound by the
        // query builder; relevance falls back to the newest order.
        return $this->projection->searchRows($criteria, $this->likeTermMatching($term), false);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function suggest(SearchTerm $term, int $limit): array
    {
        return $this->projection->prefixNameRows($term, $limit);
    }

    /**
     * MVP marker no-op: the projection IS the live Catalog table state, so
     * publish/archive invalidation needs no work (PRD §15.3 eventual
     * consistency applies only once a denormalized engine exists; a real
     * engine adapter implements re-indexing here). Logged for traceability
     * so the subscription flow is observable in development.
     */
    public function refreshProjection(int $productId): void
    {
        log_message(
            'info',
            '[search] projection refresh marker for product#{id} (live-table MVP: no-op)',
            ['id' => $productId],
        );
    }

    /**
     * MySQLi platform? (DBDriver is the documented platform discriminator:
     * 'MySQLi' for MySQL, 'SQLite3' for the test connection.)
     */
    private function isMySql(): bool
    {
        $driver = (string) $this->connection->DBDriver;

        return $driver === 'MySQLi' || $driver === 'mysql';
    }

    /**
     * FULLTEXT predicate: MATCH over the Catalog-indexed columns in natural
     * language mode, OR a tag-name EXISTS match; selects the relevance
     * score the order mapping uses. Term literals are escaped by the
     * connection (never raw user input).
     *
     * Public composition surface: the unit-lane fake-builder tests apply the
     * returned callable to a recording builder and assert the composed
     * MATCH expression without executing SQL.
     *
     * @return callable(BaseBuilder): void
     */
    public function fulltextTermMatching(SearchTerm $term): callable
    {
        $columns = implode(', ', PublishedProductProjection::fulltextColumns());
        $escaped = $this->connection->escape($term->value());
        $match   = sprintf('MATCH(%s) AGAINST (%s IN NATURAL LANGUAGE MODE)', $columns, $escaped);
        $familyOr = $this->familyIdentityExpression($term);
        $tagOr   = $this->tagMatchExpression($term);

        return static function (BaseBuilder $builder) use ($match, $familyOr, $tagOr): void {
            $builder->select(sprintf('%s AS relevance_score', $match), false);
            $builder->groupStart();
            $builder->where($match, null, false);
            $builder->orWhere($familyOr, null, false);
            $builder->orWhere($tagOr, null, false);
            $builder->groupEnd();
        };
    }

    /**
     * LIKE fallback predicate for non-MySQL platforms (CI4 example-pattern
     * branch): grouped OR over the same text columns plus the tag EXISTS
     * match; values bound by the query builder (wildcards escaped by it).
     *
     * Public composition surface for the fake-builder unit tests.
     *
     * @return callable(BaseBuilder): void
     */
    public function likeTermMatching(SearchTerm $term): callable
    {
        $value   = $term->value();
        $columns = PublishedProductProjection::termLikeColumns();
        $tagOr   = $this->tagMatchExpression($term);

        return static function (BaseBuilder $builder) use ($value, $columns, $tagOr): void {
            $builder->groupStart();
            $builder->like($columns[0], $value);

            foreach (array_slice($columns, 1) as $column) {
                $builder->orLike($column, $value);
            }

            $builder->orWhere($tagOr, null, false);
            $builder->groupEnd();
        };
    }

    /**
     * Joined font_families identity match (SRC-001 "by ... creator/foundry"):
     * OR-ed LIKE over family_name / foundry — the products FULLTEXT index
     * does not cover these columns, so both platform branches match them
     * explicitly through the projection's base joins.
     */
    private function familyIdentityExpression(SearchTerm $term): string
    {
        $pattern = $this->escapedLikePattern($term);

        return sprintf(
            // PM3-SRC-01 (PM-AUD-03): the projection joins font_families AS
            // `ff` (PublishedProductProjection::applyBaseJoins) — an unaliased
            // `font_families.family_name` is MySQL error 1054 on EVERY
            // term-carrying search. Every qualifier rides the join alias.
            '(ff.family_name LIKE %1$s OR ff.foundry LIKE %1$s)',
            $pattern,
        );
    }

    /**
     * Tag-name match (SRC-001 "by ... tag"): EXISTS over the tag mapping,
     * injection-safe — LIKE wildcards are stripped from the term and the
     * pattern is escaped by the connection.
     */
    private function tagMatchExpression(SearchTerm $term): string
    {
        $pattern = $this->escapedLikePattern($term);

        // Raw fragment: table names MUST be prefixed manually — raw where()
        // strings bypass CI4 prefixing (an unprefixed name is "no such
        // table" on the prefixed SQLite test lane).
        $tagMap   = $this->connection->prefixTable('product_tag_map');
        $tags     = $this->connection->prefixTable('tags');
        $products = $this->connection->prefixTable('products');

        return sprintf(
            'EXISTS (SELECT 1 FROM %s ptm JOIN %s t ON t.id = ptm.tag_id'
            . ' WHERE ptm.product_id = %s.id AND t.name LIKE %s)',
            $tagMap,
            $tags,
            $products,
            $pattern,
        );
    }

    /** Escaped %%term%% pattern with LIKE wildcards stripped from the term. */
    private function escapedLikePattern(SearchTerm $term): string
    {
        $safeTerm = str_replace(['%', '_', '\\'], '', $term->value());

        return $this->connection->escape('%' . $safeTerm . '%');
    }
}
