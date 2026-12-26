<?php declare(strict_types=1);
/**
 * Storefront: published product detail + interactive specimen (CAT-005).
 *
 * ViewModel-only (PRD §27.3/27.6). The specimen block is progressive
 * enhancement over resources/js/specimen.js (already linked by
 * layouts/public.php): text, size, line-height, alignment adjust
 * CLIENT-SIDE only — master font files are never touched. The ONLY
 * server call the specimen makes is the §6.12 analytics beacon
 * (catalog.specimen_interacted — fire-and-forget, best-effort;
 * CAT-005 acceptance untouched: no font-affecting request is ever
 * sent). esc() on every dynamic output.
 *
 * @var string $title
 * @var string|null $metaDescription
 * @var array<string, mixed> $product detail payload:
 *      product (row), family_name, foundry, styles, metadata,
 *      categories, tags, license_options
 *
 * STOREFRONT FM-ST-02: the licenses section carries the CSRF-protected
 * add-to-cart form — identifiers + quantity only (hidden product_slug,
 * radio license_option_id, number quantity); the price column is
 * display-only server-rendered text and AddItemToCart re-resolves the
 * live price server-side. Unpriced options render disabled (never
 * submittable). Guests submit into the session filter's login redirect.
 *
 * STOREFRONT FM-ST-07: the save-for-later section — an authenticated
 * buyer with owned lists gets ONE CSRF-protected save-to-wishlist form
 * (identifiers ONLY: hidden product_id + select wishlist_id;
 * AddItemToWishlist re-enforces the ownership/published/duplicate floors
 * server-side); guests and list-less buyers get the manager link (the
 * session filter's login redirect for guests — predictable).
 * STOREFRONT FM-ST-09: the specimen preview attribute is emitted exactly
 * data-fm-specimen-preview (bare, whitespace-delimited) so specimen.js
 * binds the controls — SpecimenMarkupTest regression-locks the
 * well-formed rendering.
 */
$product     = $product ?? [];
$p           = $product['product'] ?? [];
$styles      = $product['styles'] ?? [];
$metadata    = $product['metadata'] ?? null;
$categories  = $product['categories'] ?? [];
$tags        = $product['tags'] ?? [];
$options     = $product['license_options'] ?? [];
$wishlistLists = $wishlistLists ?? null;
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<article class="fm-catalog-detail">
    <header class="fm-catalog-detail__header">
        <h1><?= esc($p['display_name'] ?? '') ?></h1>
        <p class="fm-card-meta">
            <?= esc($product['family_name'] ?? '') ?>
            <?php if (! empty($product['foundry'])): ?> · <?= esc($product['foundry']) ?><?php endif; ?>
        </p>
        <?php if (isset($p['short_description']) && $p['short_description'] !== null): ?>
            <p class="fm-muted"><?= esc($p['short_description']) ?></p>
        <?php endif; ?>

        <?php if ($categories !== [] || $tags !== []): ?>
            <p>
                <?php foreach ($categories as $category): ?>
                    <span class="fm-badge"><?= esc($category['name'] ?? '') ?></span>
                <?php endforeach; ?>
                <?php foreach ($tags as $tag): ?>
                    <span class="fm-badge fm-badge--ok"><?= esc($tag['name'] ?? '') ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>

        <?php if (isset($p['price_amount_minor']) && $p['price_amount_minor'] !== null): ?>
            <p class="fm-money">
                <?= esc(number_format(((int) $p['price_amount_minor']) / 100, 2)) ?> <?= esc($p['currency'] ?? '') ?>
            </p>
        <?php else: ?>
            <p class="fm-muted">Pricing not configured yet.</p>
        <?php endif; ?>
    </header>

    <?php if ($styles !== []): ?>
        <section class="fm-catalog-detail__styles" aria-labelledby="styles-heading">
            <h2 id="styles-heading">Styles in this family</h2>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">#</th>
                    <th scope="col">Name</th>
                    <th scope="col">Weight</th>
                    <th scope="col">Width</th>
                    <th scope="col">Slant</th>
                    <th scope="col">Style</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($styles as $index => $style): ?>
                    <tr>
                        <td><?= esc((string) ($index + 1)) ?></td>
                        <td><?= esc($style['name'] ?? '') ?></td>
                        <td><?= esc($style['weight'] ?? '—') ?></td>
                        <td><?= esc($style['width'] ?? '—') ?></td>
                        <td><?= esc($style['slant'] ?? '—') ?></td>
                        <td><?= esc($style['style'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    <?php else: ?>
        <div class="fm-empty" role="note">
            <p>No font styles have been added to this family yet.</p>
        </div>
    <?php endif; ?>

    <!-- CAT-005: editable specimen (client-side only; never a server write
         to master files). Driven by resources/js/specimen.js via the
         data-fm-specimen* hooks below. The §6.12 analytics beacon attrs
         (product id + endpoint + session-stable CSRF hash) live here:
         tokenRandomize=false keeps the embedded token valid. -->
    <section class="fm-specimen" data-fm-specimen aria-labelledby="specimen-heading"
             data-product-id="<?= esc((string) ($p['id'] ?? '0')) ?>"
             data-endpoint="<?= esc(site_url('catalog/specimens/interaction')) ?>"
             data-csrf="<?= esc(csrf_hash()) ?>">
        <h2 id="specimen-heading">Try it</h2>
        <div class="fm-specimen-preview" data-fm-specimen-preview
             data-initial="<?= esc($product['family_name'] ?? '') ?>"><?= esc($product['family_name'] ?? '') ?></div>
        <div class="fm-specimen-controls">
            <label>
                <span class="fm-muted">Text</span>
                <input type="text" data-fm-specimen-text
                       value="<?= esc($product['family_name'] ?? '') ?>" maxlength="120">
            </label>
            <label>
                <span class="fm-muted">Size <span data-fm-specimen-size-value>28px</span></span>
                <input type="range" min="12" max="96" step="1" value="28" data-fm-specimen-size>
            </label>
            <label>
                <span class="fm-muted">Line height</span>
                <input type="range" min="1" max="3" step="0.05" value="1.4" data-fm-specimen-leading>
            </label>
            <label>
                <span class="fm-muted">Alignment</span>
                <select data-fm-specimen-align>
                    <option value="left" selected>Left</option>
                    <option value="center">Center</option>
                    <option value="right">Right</option>
                </select>
            </label>
        </div>
    </section>

    <?php if ($metadata !== null): ?>
        <section class="fm-catalog-detail__metadata" aria-labelledby="metadata-heading">
            <h2 id="metadata-heading">Glyph &amp; language metadata</h2>
            <dl class="fm-table">
                <div><dt>Classification</dt><dd><?= esc($metadata['classification'] ?? '') ?></dd></div>
                <?php if (! empty($metadata['supported_languages'])): ?>
                    <div><dt>Supported languages</dt>
                        <dd><?= esc(implode(', ', array_map('strval', (array) $metadata['supported_languages']))) ?></dd></div>
                <?php endif; ?>
                <?php if (! empty($metadata['supported_scripts'])): ?>
                    <div><dt>Supported scripts</dt>
                        <dd><?= esc(implode(', ', array_map('strval', (array) $metadata['supported_scripts']))) ?></dd></div>
                <?php endif; ?>
                <?php if (! empty($metadata['opentype_features'])): ?>
                    <div><dt>OpenType features</dt>
                        <dd><?= esc(implode(', ', array_map('strval', (array) $metadata['opentype_features']))) ?></dd></div>
                <?php endif; ?>
                <?php if (! empty($metadata['variable_axes'])): ?>
                    <div><dt>Variable axes</dt>
                        <dd><?= esc(implode(', ', array_map('strval', (array) $metadata['variable_axes']))) ?></dd></div>
                <?php endif; ?>
                <div>
                    <dt>Metadata source</dt>
                    <dd><?= esc($metadata['metadata_source'] ?? '') ?></dd>
                </div>
            </dl>
        </section>
    <?php endif; ?>

    <?php if ($options !== []): ?>
        <?php
        // STOREFRONT FM-ST-02: an option is SUBMITTABLE only when a price
        // resolves server-side (option override or the product base) — the
        // add-to-cart form submits identifiers + quantity ONLY, never a
        // price; AddItemToCart re-resolves the live price at mutation time.
        $optionIsPriced = static fn (array $option): bool => ($option['price_override'] ?? null) !== null
            || (isset($p['price_amount_minor']) && $p['price_amount_minor'] !== null);
        ?>
        <section class="fm-catalog-detail__licenses" aria-labelledby="licenses-heading">
            <h2 id="licenses-heading">Licenses</h2>
            <form method="post" action="/cart/items" class="fm-license-form" aria-describedby="licenses-heading">
                <?= csrf_input() ?>
                <input type="hidden" name="product_slug" value="<?= esc($p['slug'] ?? '') ?>">
                <table class="fm-table">
                    <thead>
                    <tr>
                        <th scope="col">Choose</th>
                        <th scope="col">License</th>
                        <th scope="col">Price</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($options as $option): ?>
                        <tr>
                            <td>
                                <?php if ($optionIsPriced($option)): ?>
                                    <input type="radio" name="license_option_id" required
                                           value="<?= esc((string) ($option['id'] ?? 0)) ?>"
                                           aria-label="<?= esc('Buy under ' . ($option['template_name'] ?? ('Template #' . ($option['license_template_id'] ?? 0)))) ?>"
                                           <?= ! empty($option['is_default']) ? 'checked' : '' ?>>
                                <?php else: ?>
                                    <input type="radio" name="license_option_id"
                                           value="<?= esc((string) ($option['id'] ?? 0)) ?>" disabled>
                                    <span class="fm-muted">Unavailable</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= esc($option['template_name'] ?? ('Template #' . ($option['license_template_id'] ?? 0))) ?>
                                <?php if (! empty($option['is_default'])): ?>
                                    <span class="fm-badge fm-badge--ok">Default</span>
                                <?php endif; ?>
                            </td>
                            <td class="fm-money">
                                <?php if (isset($option['price_override']) && $option['price_override'] !== null): ?>
                                    <?= esc(number_format(((int) $option['price_override']) / 100, 2)) ?> <?= esc($p['currency'] ?? '') ?>
                                <?php elseif (isset($p['price_amount_minor']) && $p['price_amount_minor'] !== null): ?>
                                    <?= esc(number_format(((int) $p['price_amount_minor']) / 100, 2)) ?> <?= esc($p['currency'] ?? '') ?>
                                <?php else: ?>
                                    <span class="fm-muted">To be configured</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="fm-license-form__controls">
                    <label for="fm-add-quantity">Quantity</label>
                    <input type="number" id="fm-add-quantity" name="quantity"
                           value="1" min="<?= \Modules\Cart\Config\CartRules::QUANTITY_MIN ?>"
                           max="<?= \Modules\Cart\Config\CartRules::QUANTITY_MAX ?>" required>
                    <button type="submit" class="fm-btn fm-btn--primary">Add to cart</button>
                </div>
            </form>
            <p class="fm-muted">Purchases snapshot the price and license at checkout time.</p>
        </section>
    <?php else: ?>
        <div class="fm-empty" role="note">
            <p>No license options configured for this product yet.</p>
        </div>
    <?php endif; ?>

    <?php
    // STOREFRONT FM-ST-07: product-level save-to-wishlist entry point.
    // An authenticated buyer with owned lists gets ONE CSRF-protected
    // form submitting identifiers ONLY (hidden product_id + select
    // wishlist_id) — AddItemToWishlist re-enforces ownership + the
    // published floor server-side (hidden ids are cosmetic,
    // RBAC-REQ-04). Guests and list-less buyers get the manager link;
    // guests land in the session filter's login redirect.
    ?>
    <section class="fm-catalog-detail__wishlist" aria-labelledby="wishlist-heading">
        <h2 id="wishlist-heading">Save for later</h2>
        <?php if (is_array($wishlistLists) && $wishlistLists !== []): ?>
            <form method="post" action="<?= esc(route_to('engagement-wishlist-add-for-product')) ?>" class="fm-wishlist-form">
                <?= csrf_input() ?>
                <input type="hidden" name="product_id" value="<?= esc((string) ($p['id'] ?? 0)) ?>">
                <label for="fm-wishlist-select">Wishlist</label>
                <select name="wishlist_id" id="fm-wishlist-select" required>
                    <?php foreach ($wishlistLists as $list): ?>
                        <option value="<?= esc((string) ($list['id'] ?? 0)) ?>"><?= esc((string) ($list['name'] ?? '')) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="fm-btn">Save to wishlist</button>
            </form>
            <p class="fm-muted">Only your own lists appear here — the account
               manager remains the full management surface.</p>
        <?php else: ?>
            <p>
                <a href="<?= esc(route_to('engagement-account-wishlists')) ?>">Save to a wishlist</a>
                <span class="fm-muted">— sign in and keep fonts you like handy.</span>
            </p>
        <?php endif; ?>
    </section>

    <?php if (isset($p['full_description']) && $p['full_description'] !== null): ?>
        <section class="fm-catalog-detail__description" aria-labelledby="about-heading">
            <h2 id="about-heading">About this family</h2>
            <p><?= nl2br(esc($p['full_description'])) ?></p>
        </section>
    <?php endif; ?>
    <?php if (isset($p['design_story']) && $p['design_story'] !== null): ?>
        <section aria-labelledby="story-heading">
            <h2 id="story-heading">Design story</h2>
            <p><?= nl2br(esc($p['design_story'])) ?></p>
        </section>
    <?php endif; ?>
    <?php if (isset($p['usage_notes']) && $p['usage_notes'] !== null): ?>
        <section aria-labelledby="usage-heading">
            <h2 id="usage-heading">Usage notes</h2>
            <p><?= nl2br(esc($p['usage_notes'])) ?></p>
        </section>
    <?php endif; ?>

    <?php $related = $product['related_products'] ?? []; ?>
    <?php if ($related !== []): ?>
        <section class="fm-catalog-detail__related" aria-labelledby="related-heading">
            <h2 id="related-heading">Related fonts</h2>
            <p class="fm-muted">Derived transparently from shared categories and tags —
               published families only.</p>
            <div class="fm-grid">
                <?php foreach ($related as $relative): ?>
                    <article class="fm-card">
                        <a class="fm-card-cover" href="/catalog/products/<?= esc($relative['slug'] ?? '') ?>"
                           aria-hidden="true" tabindex="-1">Aa</a>
                        <div class="fm-card-body">
                            <h3 class="fm-card-title">
                                <a href="/catalog/products/<?= esc($relative['slug'] ?? '') ?>">
                                    <?= esc($relative['display_name'] ?? '') ?>
                                </a>
                            </h3>
                            <p class="fm-card-meta">
                                <?= esc($relative['family_name'] ?? '') ?>
                                <?php if (! empty($relative['foundry'])): ?> · <?= esc($relative['foundry']) ?><?php endif; ?>
                            </p>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</article>
<?= $this->endSection() ?>
