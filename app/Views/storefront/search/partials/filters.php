<?php declare(strict_types=1);
/**
 * Storefront: search filter form partial (SRC-002).
 *
 * ViewModel-only (PRD §27.3): echoed filter values and the controller's
 * option lists; no taxonomy queries here (valid/active option values are a
 * Catalog read-contract concern — recorded as NEEDS_REVIEW in the module
 * report; the inputs accept the documented slug contract meanwhile).
 *
 * All fields live inside the SAME GET /search form as the term input, so
 * term + filters + sort are submitted together and the combined query is
 * rebuilt server-side into one indexed query (SRC-002).
 *
 * @var array<string, string> $filters
 * @var list<string> $classificationOptions
 * @var list<string> $sortOptions
 * @var string $activeSort
 */
$filters               = $filters ?? [];
$classificationOptions = $classificationOptions ?? [];
$sortOptions           = $sortOptions ?? [];
$activeSort            = $activeSort ?? 'relevance';
?>
<fieldset class="fm-search__filters">
    <legend>Filters</legend>

    <div class="fm-form__row">
        <label class="fm-form__label" for="fm-filter-classification">Classification</label>
        <select id="fm-filter-classification" name="classification">
            <option value="">Any</option>
            <?php foreach ($classificationOptions as $option): ?>
                <?php if (($filters['classification'] ?? '') === $option): ?>
                    <option value="<?= esc($option) ?>" selected><?= esc($option) ?></option>
                <?php else: ?>
                    <option value="<?= esc($option) ?>"><?= esc($option) ?></option>
                <?php endif; ?>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="fm-form__row">
        <label class="fm-form__label" for="fm-filter-category">Category slug</label>
        <input type="text" id="fm-filter-category" name="category" maxlength="191"
               value="<?= esc($filters['category'] ?? '') ?>" placeholder="e.g. display">
    </div>

    <div class="fm-form__row">
        <label class="fm-form__label" for="fm-filter-tag">Tag slug</label>
        <input type="text" id="fm-filter-tag" name="tag" maxlength="191"
               value="<?= esc($filters['tag'] ?? '') ?>" placeholder="e.g. editorial">
    </div>

    <div class="fm-form__row">
        <label class="fm-form__label" for="fm-filter-style">Style descriptor</label>
        <input type="text" id="fm-filter-style" name="style" maxlength="191"
               value="<?= esc($filters['style'] ?? '') ?>" placeholder="e.g. bold">
    </div>

    <div class="fm-form__row fm-form__row--pair">
        <div>
            <label class="fm-form__label" for="fm-filter-price-min">Min price (minor units)</label>
            <input type="number" id="fm-filter-price-min" name="price_min" min="0" step="1"
                   value="<?= esc($filters['price_min'] ?? '') ?>" inputmode="numeric">
        </div>
        <div>
            <label class="fm-form__label" for="fm-filter-price-max">Max price (minor units)</label>
            <input type="number" id="fm-filter-price-max" name="price_max" min="0" step="1"
                   value="<?= esc($filters['price_max'] ?? '') ?>" inputmode="numeric">
        </div>
    </div>

    <div class="fm-form__row">
        <label class="fm-form__label" for="fm-filter-sort">Sort by</label>
        <select id="fm-filter-sort" name="sort">
            <?php foreach ($sortOptions as $option): ?>
                <?php if ($activeSort === $option): ?>
                    <option value="<?= esc($option) ?>" selected><?= esc($option) ?></option>
                <?php else: ?>
                    <option value="<?= esc($option) ?>"><?= esc($option) ?></option>
                <?php endif; ?>
            <?php endforeach; ?>
        </select>
    </div>

    <button type="submit" class="fm-btn fm-btn--ghost">Apply filters</button>
    <a class="fm-btn fm-btn--ghost" href="/search">Clear</a>
    <p class="fm-muted fm-form__hint">Price bounds are integer minor units (e.g. 1999 = 19.99).</p>
</fieldset>
