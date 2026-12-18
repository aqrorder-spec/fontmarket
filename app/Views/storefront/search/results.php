<?php declare(strict_types=1);
/**
 * Storefront: search results page (SRC-001/002/003).
 *
 * ViewModel-only (PRD §27.3/§27.6): the controller passed row arrays,
 * echoed filter values, and a pagination block with pre-built URLs; no
 * queries, no URL assembly, no permission logic here. esc() on every
 * dynamic output. States rendered: loading (progressive-enhancement
 * marker), empty (no results / no constraints yet), error (validation /
 * domain / availability failure), results grid.
 *
 * @var string $title
 * @var string|null $metaDescription
 * @var string $queryTerm
 * @var bool $hasUserConstraints
 * @var list<array<string, mixed>> $results
 * @var int $resultCount
 * @var string|null $searchError
 * @var array<string, string> $validationErrors
 * @var array<string, string> $filters
 * @var list<string> $classificationOptions
 * @var list<string> $sortOptions
 * @var string $activeSort
 * @var int $perPage
 * @var array<string, int|bool|string|null> $pagination
 */
$title                = $title ?? 'Search';
$metaDescription      = $metaDescription ?? null;
$queryTerm            = $queryTerm ?? '';
$hasUserConstraints   = $hasUserConstraints ?? false;
$results              = $results ?? [];
$resultCount          = $resultCount ?? 0;
$searchError          = $searchError ?? null;
$validationErrors     = $validationErrors ?? [];
$filters              = $filters ?? [];
$classificationOptions = $classificationOptions ?? [];
$sortOptions          = $sortOptions ?? [];
$activeSort           = $activeSort ?? 'relevance';
$perPage             = $perPage ?? 24;
$pagination           = $pagination ?? [];
?>
<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-search" aria-label="Search results">
    <header class="fm-search__header">
        <h1>Search fonts</h1>

        <form class="fm-search__form" method="get" action="/search" role="search">
            <label class="fm-form__label" for="fm-search-q">Search by name, foundry, tag, or description</label>
            <input
                type="search"
                id="fm-search-q"
                name="q"
                maxlength="191"
                value="<?= esc($queryTerm) ?>"
                placeholder="e.g. Grotesk, serif, Foundry Name"
                autocomplete="off"
                data-fm-suggest-input
            >
            <input type="hidden" name="perPage" value="<?= esc((string) $perPage) ?>">

            <datalist id="fm-search-suggestions" data-fm-suggest-list></datalist>

            <?= view('storefront/search/partials/filters', [
                'filters'               => $filters,
                'classificationOptions' => $classificationOptions,
                'sortOptions'           => $sortOptions,
                'activeSort'            => $activeSort,
            ]) ?>

            <button type="submit" class="fm-btn fm-btn--primary">Search</button>
        </form>
    </header>

    <?php if ($searchError !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert">
            <p><?= esc($searchError) ?></p>
            <?php if ($validationErrors !== []): ?>
                <ul class="fm-form__error-list">
                    <?php foreach ($validationErrors as $field => $message): ?>
                        <li class="fm-form__error"><?= esc($field) ?>: <?= esc($message) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="fm-search__loading" data-fm-loading hidden role="status">
        <p>Searching the catalog…</p>
    </div>

    <?php if ($searchError === null && $results === []): ?>
        <div class="fm-empty" role="status">
            <?php if ($hasUserConstraints): ?>
                <p>No products match
                    <?php if ($queryTerm !== ''): ?>
                        “<?= esc($queryTerm) ?>”
                    <?php else: ?>
                        the selected filters
                    <?php endif; ?>
                    yet. Try a different term or loosen the filters.</p>
            <?php else: ?>
                <p>Enter a search term or pick filters to explore the published catalog.</p>
            <?php endif; ?>
        </div>
    <?php elseif ($searchError === null): ?>
        <?php
        $countPhrase = $resultCount . ' ' . ($resultCount === 1 ? 'product' : 'products')
            . ($queryTerm !== '' ? ' for “' . $queryTerm . '”' : '');
        ?>
        <p class="fm-muted" role="status"><?= esc($countPhrase) ?></p>

        <ul class="fm-grid">
            <?php foreach ($results as $result): ?>
                <li class="fm-grid__item fm-card">
                    <h2 class="fm-card__title">
                        <a href="/catalog/products/<?= esc((string) ($result['slug'] ?? '')) ?>">
                            <?= esc((string) ($result['display_name'] ?? '')) ?>
                        </a>
                    </h2>
                    <p class="fm-card__meta fm-muted">
                        <?= esc((string) ($result['family_name'] ?? '')) ?>
                        · by <?= esc((string) ($result['foundry'] ?? '')) ?>
                    </p>
                    <?php if (($result['classification'] ?? null) !== null): ?>
                        <span class="fm-badge"><?= esc((string) ($result['classification'] ?? '')) ?></span>
                    <?php endif; ?>
                    <?php if ((string) ($result['short_description'] ?? '') !== ''): ?>
                        <p class="fm-card__description"><?= esc((string) ($result['short_description'] ?? '')) ?></p>
                    <?php endif; ?>
                    <p class="fm-card__price">
                        <span class="fm-price">
                            <?= esc((string) ($result['price_display'] ?? '0.00')) ?>
                            <span class="fm-muted"><?= esc((string) ($result['currency'] ?? '')) ?></span>
                        </span>
                    </p>
                </li>
            <?php endforeach; ?>
        </ul>

        <nav class="fm-pagination" aria-label="Search results pagination">
            <?php if ((bool) ($pagination['hasPrevious'] ?? false) && ($pagination['prevUrl'] ?? null) !== null): ?>
                <a class="fm-btn fm-btn--ghost" href="<?= esc((string) $pagination['prevUrl']) ?>">Previous</a>
            <?php endif; ?>
            <span class="fm-muted">
                Page <?= esc((string) ($pagination['page'] ?? 1)) ?>
                of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?>
                (<?= esc((string) ($pagination['total'] ?? 0)) ?> products)
            </span>
            <?php if ((bool) ($pagination['hasNext'] ?? false) && ($pagination['nextUrl'] ?? null) !== null): ?>
                <a class="fm-btn fm-btn--ghost" href="<?= esc((string) $pagination['nextUrl']) ?>">Next</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
