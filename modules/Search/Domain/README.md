# Search module — domain notes

## No own tables / no migrations (recorded decision)

The Search module owns **no tables and ships no migrations** (PRD §8.2 module
inventory; REA-MAP §3 row 5: "no own tables — DB search projection"; ADR-0009:
MySQL FULLTEXT for MVP). The MVP "search projection" is a **read-only query**
over the Catalog module's tables, executed against the FULLTEXT index the
Catalog migration creates (PRD §6.3 searchable attributes). The Search module
never writes to Catalog-owned tables (PRD §8.3); the only write-side gesture is
the no-op `refreshProjection()` marker behind the Catalog domain-event
subscriptions (see `Config/Services.php`).

When a dedicated engine (Meilisearch/OpenSearch/Elastic) replaces the MySQL
adapter (SRC-005, DEC-018), the index storage lands as Search-owned tables at
that point — with the ADR-0009 `SearchIndexingPort` naming reconciliation.

## Catalog table/column assumptions (single reconciliation point)

Every Catalog table/column name this module reads is centralized as constants
in `Modules\Search\Infrastructure\Repositories\PublishedProductProjection`.
If the parallel Catalog module's migration diverges from those assumptions,
that single file is the reconciliation point (assumptions are also listed in
the module authoring report).

## Result eligibility (SRC-001)

Results are scoped to `products.status = 'published'` only (never
draft/submitted/under_review/changes_requested/rejected/suspended/archived —
a product reaches `published` exclusively through the approved path of the
PRD §6.3 status machine). Creator-side eligibility (e.g. a creator suspended
after publish) is an open reconciliation item recorded as NEEDS_REVIEW in the
module report — no PRD-silent rule was invented.
