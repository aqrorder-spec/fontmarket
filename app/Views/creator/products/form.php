<?php declare(strict_types=1);
/**
 * Creator: product create/edit form (CAT-001/002/003/004/006).
 *
 * ViewModel-only (PRD §27.3/27.6): capability-free data passed by the
 * controller; every write goes to its own POST endpoint (one application
 * service per action — CONVENTIONS). esc() on every dynamic output; CSRF
 * token in every form. States: per-field validation errors, flash
 * notice/error, empty styles/metadata/options panels.
 *
 * @var string $title
 * @var array<string, string> $form
 * @var array<string, string> $errors
 * @var array<string, string> $flashErrors
 * @var string $action
 * @var int|null $productId
 * @var array<string, mixed>|null $product
 * @var array<string, mixed>|null $metadata
 * @var list<array<string, mixed>> $styles
 * @var list<array<string, mixed>> $assignedCategories
 * @var list<array<string, mixed>> $assignedTags
 * @var list<array<string, mixed>> $licenseOptions
 * @var list<array<string, mixed>> $activeCategories
 * @var list<array<string, mixed>> $activeTags
 * @var list<array<string, mixed>> $licenseTemplates
 * @var string $submitLabel
 * @var string|null $success
 */
$title            = $title ?? 'Product';
$form             = $form ?? [];
$errors           = $errors ?? [];
$flashErrors      = $flashErrors ?? [];
$action           = $action ?? 'creator/products';
$productId        = $productId ?? null;
$product          = $product ?? null;
$metadata         = $metadata ?? null;
$styles           = $styles ?? [];
$assignedCategories = $assignedCategories ?? [];
$assignedTags     = $assignedTags ?? [];
$licenseOptions   = $licenseOptions ?? [];
$activeCategories = $activeCategories ?? [];
$activeTags       = $activeTags ?? [];
$licenseTemplates = $licenseTemplates ?? [];
$submitLabel      = $submitLabel ?? 'Save';
$success          = $success ?? null;

$classificationOptions = [
    'serif', 'sans', 'mono', 'display', 'script', 'handwriting', 'variable', 'other',
];

$assignedCategoryIds = array_map(
    static fn (array $row): string => (string) ($row['id'] ?? ''),
    $assignedCategories,
);
$assignedTagIds = array_map(
    static fn (array $row): string => (string) ($row['id'] ?? ''),
    $assignedTags,
);

$optionByTemplateId = [];

foreach ($licenseOptions as $option) {
    $optionByTemplateId[(string) ($option['license_template_id'] ?? '')] = $option;
}

$joinList = static fn (?array $values): string => $values === null ? '' : implode(', ', array_map('strval', $values));
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-form fm-form--wide">
    <h1><?= $productId === null ? 'New font family product' : 'Edit product' ?></h1>
    <p class="fm-muted">A product is one font family with one or more styles (CAT-001/002).
       Drafts are private until moderation approves and you publish (CAT-007).</p>

    <?php if ($success !== null): ?>
        <div class="fm-flash fm-flash--ok" role="status"><?= esc($success) ?></div>
    <?php endif; ?>
    <?php if ($flashErrors !== []): ?>
        <div class="fm-flash fm-flash--error" role="alert">
            <ul>
                <?php foreach ($flashErrors as $key => $message): ?>
                    <li><?= esc($key) ?>: <?= esc($message) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="fm-flash fm-flash--error" role="alert">
            <ul>
                <?php foreach ($errors as $key => $message): ?>
                    <li><?= esc($key) ?>: <?= esc($message) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($productId !== null && $product !== null): ?>
        <p class="fm-muted">
            Status: <span class="fm-badge"><?= esc($product['status'] ?? '') ?></span>
            · Version <span class="fm-mono">v<?= esc((string) ($product['version'] ?? 1)) ?></span>
            <?php if (! empty($product['editable_hint'])): ?><?= esc($product['editable_hint']) ?><?php endif; ?>
        </p>
    <?php endif; ?>

    <!-- Identity + descriptions (CAT-001) -->
    <form class="fm-form__body" method="post" action="<?= esc($action) ?>">
        <?= csrf_input() ?>

        <label for="display_name">Display name</label>
        <input type="text" id="display_name" name="display_name" maxlength="191" required
               value="<?= esc($form['display_name'] ?? '') ?>">
        <?php if (isset($errors['display_name'])): ?>
            <p class="fm-field-error" role="alert"><?= esc($errors['display_name']) ?></p>
        <?php endif; ?>

        <label for="family_name">Font family name</label>
        <input type="text" id="family_name" name="family_name" maxlength="191" required
               value="<?= esc($form['family_name'] ?? '') ?>">
        <?php if (isset($errors['family_name'])): ?>
            <p class="fm-field-error" role="alert"><?= esc($errors['family_name']) ?></p>
        <?php endif; ?>

        <label for="foundry">Foundry</label>
        <input type="text" id="foundry" name="foundry" maxlength="191"
               value="<?= esc($form['foundry'] ?? '') ?>">

        <label for="slug">Slug (url-safe, unique)</label>
        <input type="text" id="slug" name="slug" maxlength="191" required
               value="<?= esc($form['slug'] ?? '') ?>">
        <?php if (isset($errors['slug'])): ?>
            <p class="fm-field-error" role="alert"><?= esc($errors['slug']) ?></p>
        <?php endif; ?>

        <label for="short_description">Short description (max 255)</label>
        <input type="text" id="short_description" name="short_description" maxlength="255"
               value="<?= esc($form['short_description'] ?? '') ?>">

        <label for="full_description">Full description</label>
        <textarea id="full_description" name="full_description" rows="4"><?= esc($form['full_description'] ?? '') ?></textarea>

        <label for="design_story">Design story</label>
        <textarea id="design_story" name="design_story" rows="3"><?= esc($form['design_story'] ?? '') ?></textarea>

        <label for="usage_notes">Usage notes</label>
        <textarea id="usage_notes" name="usage_notes" rows="3"><?= esc($form['usage_notes'] ?? '') ?></textarea>

        <button type="submit" class="fm-btn"><?= esc($submitLabel) ?></button>
    </form>

    <?php if ($productId !== null): ?>
        <?php
        // Only draft/changes_requested products show the editing panels
        // (ProductNotEditable is enforced server-side; the hint here is
        // presentation-only state, not an authorization decision).
        $editable = in_array($product['status'] ?? '', ['draft', 'changes_requested'], true);
        ?>
        <?php if (! $editable): ?>
            <div class="fm-empty" role="note">
                <p>Content panels are read-only while the product is
                   “<?= esc($product['status'] ?? '') ?>”. Details can be edited again once
                   the product is back in draft (changes requested flow).</p>
            </div>
        <?php else: ?>

            <!-- Font styles (CAT-002) -->
            <section class="fm-form__panel" aria-labelledby="styles-panel">
                <h2 id="styles-panel">Font styles</h2>
                <?php if ($styles === []): ?>
                    <div class="fm-empty" role="note"><p>No styles yet — add the first one below.</p></div>
                <?php else: ?>
                    <table class="fm-table">
                        <thead>
                        <tr>
                            <th scope="col">Order</th>
                            <th scope="col">Name</th>
                            <th scope="col">Weight</th>
                            <th scope="col">Width</th>
                            <th scope="col">Slant</th>
                            <th scope="col">Style</th>
                            <th scope="col">Remove</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($styles as $style): ?>
                            <tr>
                                <td class="fm-mono"><?= esc((string) ($style['sort_order'] ?? 0)) ?></td>
                                <td><?= esc($style['name'] ?? '') ?></td>
                                <td><?= esc($style['weight'] ?? '—') ?></td>
                                <td><?= esc($style['width'] ?? '—') ?></td>
                                <td><?= esc($style['slant'] ?? '—') ?></td>
                                <td><?= esc($style['style'] ?? '—') ?></td>
                                <td>
                                    <form method="post" action="/creator/products/<?= esc((string) $productId) ?>/styles/<?= esc((string) ($style['id'] ?? 0)) ?>/remove">
                                        <?= csrf_input() ?>
                                        <button type="submit" class="fm-btn fm-btn--danger">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>

                    <form method="post" action="/creator/products/<?= esc((string) $productId) ?>/styles/reorder">
                        <?= csrf_input() ?>
                        <label for="style_order">Reorder (comma-separated style ids, e.g.
                            “<?= esc(implode(',', array_map(static fn (array $s): string => (string) ($s['id'] ?? 0), $styles))) ?>”)</label>
                        <input type="text" id="style_order" name="style_order"
                               value="<?= esc(implode(',', array_map(static fn (array $s): string => (string) ($s['id'] ?? 0), $styles))) ?>">
                        <button type="submit" class="fm-btn fm-btn--ghost">Save order</button>
                    </form>
                <?php endif; ?>

                <form method="post" action="/creator/products/<?= esc((string) $productId) ?>/styles/add">
                    <?= csrf_input() ?>
                    <h3>Add a style</h3>
                    <label for="style-name">Name (e.g. Regular)</label>
                    <input type="text" id="style-name" name="name" maxlength="191" required>

                    <label for="style-weight">Weight</label>
                    <input type="text" id="style-weight" name="weight" maxlength="32">

                    <label for="style-width">Width</label>
                    <input type="text" id="style-width" name="width" maxlength="32">

                    <label for="style-slant">Slant</label>
                    <input type="text" id="style-slant" name="slant" maxlength="32">

                    <label for="style-style">Style</label>
                    <input type="text" id="style-style" name="style" maxlength="64">

                    <button type="submit" class="fm-btn">Add style</button>
                </form>
            </section>

            <!-- Glyph/language metadata (CAT-004) -->
            <section class="fm-form__panel" aria-labelledby="metadata-panel">
                <h2 id="metadata-panel">Glyph &amp; language metadata</h2>
                <p class="fm-muted">Source is recorded as creator input; automated analysis
                   metadata arrives with the asset pipeline later.</p>
                <form method="post" action="/creator/products/<?= esc((string) $productId) ?>/metadata">
                    <?= csrf_input() ?>
                    <label for="classification">Classification</label>
                    <select id="classification" name="classification" required>
                        <?php foreach ($classificationOptions as $classification): ?>
                            <option value="<?= esc($classification) ?>"
                                <?= (($metadata['classification'] ?? '') === $classification) ? 'selected' : '' ?>>
                                <?= esc($classification) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <label for="variable_axes">Variable axes (comma-separated)</label>
                    <input type="text" id="variable_axes" name="variable_axes"
                           value="<?= esc($joinList($metadata['variable_axes'] ?? null)) ?>">

                    <label for="supported_scripts">Supported scripts (comma-separated)</label>
                    <input type="text" id="supported_scripts" name="supported_scripts"
                           value="<?= esc($joinList($metadata['supported_scripts'] ?? null)) ?>">

                    <label for="supported_languages">Supported languages (comma-separated)</label>
                    <input type="text" id="supported_languages" name="supported_languages"
                           value="<?= esc($joinList($metadata['supported_languages'] ?? null)) ?>">

                    <label for="opentype_features">OpenType features (comma-separated)</label>
                    <input type="text" id="opentype_features" name="opentype_features"
                           value="<?= esc($joinList($metadata['opentype_features'] ?? null)) ?>">

                    <button type="submit" class="fm-btn">Save metadata</button>
                </form>
            </section>

            <!-- Taxonomy (CAT-003) -->
            <section class="fm-form__panel" aria-labelledby="taxonomy-panel">
                <h2 id="taxonomy-panel">Categories &amp; tags</h2>
                <p class="fm-muted">Only active values are offered (inactive values are rejected).</p>
                <form method="post" action="/creator/products/<?= esc((string) $productId) ?>/taxonomy">
                    <?= csrf_input() ?>
                    <fieldset>
                        <legend>Categories</legend>
                        <?php if ($activeCategories === []): ?>
                            <p class="fm-muted">No active categories configured by admins yet.</p>
                        <?php endif; ?>
                        <?php foreach ($activeCategories as $category): ?>
                            <label>
                                <input type="checkbox" name="categories[]" value="<?= esc((string) ($category['id'] ?? 0)) ?>"
                                    <?= in_array((string) ($category['id'] ?? ''), $assignedCategoryIds, true) ? 'checked' : '' ?>>
                                <?= esc($category['name'] ?? '') ?>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <fieldset>
                        <legend>Tags</legend>
                        <?php if ($activeTags === []): ?>
                            <p class="fm-muted">No active tags configured by admins yet.</p>
                        <?php endif; ?>
                        <?php foreach ($activeTags as $tag): ?>
                            <label>
                                <input type="checkbox" name="tags[]" value="<?= esc((string) ($tag['id'] ?? 0)) ?>"
                                    <?= in_array((string) ($tag['id'] ?? ''), $assignedTagIds, true) ? 'checked' : '' ?>>
                                <?= esc($tag['name'] ?? '') ?>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <button type="submit" class="fm-btn">Save taxonomy</button>
                </form>
            </section>

            <!-- Pricing + license options (CAT-006) -->
            <section class="fm-form__panel" aria-labelledby="pricing-panel">
                <h2 id="pricing-panel">Pricing &amp; license options</h2>
                <p class="fm-muted">Prices are stored server-side as integer minor units.
                   Checkout snapshots the configuration at purchase time.</p>
                <form method="post" action="/creator/products/<?= esc((string) $productId) ?>/pricing">
                    <?= csrf_input() ?>
                    <label for="price">Product price (decimal, e.g. 19.00)</label>
                    <input type="text" id="price" name="price" inputmode="decimal"
                           value="<?= esc(isset($product['price_amount_minor']) && $product['price_amount_minor'] !== null
                               ? number_format(((int) $product['price_amount_minor']) / 100, 2, '.', '')
                               : '') ?>">

                    <label for="currency">Currency (ISO 4217, 3 letters)</label>
                    <input type="text" id="currency" name="currency" maxlength="3"
                           value="<?= esc($product['currency'] ?? 'USD') ?>">

                    <h3>License options</h3>
                    <?php if ($licenseTemplates === []): ?>
                        <div class="fm-empty" role="note">
                            <p>No active platform license templates yet (admins manage them under
                               /admin/licenses — DEC-013).</p>
                        </div>
                    <?php else: ?>
                        <table class="fm-table">
                            <thead>
                            <tr>
                                <th scope="col">Offer</th>
                                <th scope="col">License</th>
                                <th scope="col">Price override (optional)</th>
                                <th scope="col">Default</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($licenseTemplates as $template): ?>
                                <?php
                                $templateId = (string) ($template['id'] ?? $template->id ?? 0);
                                $option     = $optionByTemplateId[$templateId] ?? null;
                                ?>
                                <tr>
                                    <td>
                                        <input type="checkbox" name="options[<?= esc($templateId) ?>][is_active]" value="1"
                                            <?= ($option === null || (bool) ($option['is_active'] ?? true)) ? 'checked' : '' ?>>
                                    </td>
                                    <td><?= esc($template['name'] ?? $template->name ?? '') ?></td>
                                    <td>
                                        <input type="text" name="options[<?= esc($templateId) ?>][price]" inputmode="decimal"
                                               value="<?= esc(isset($option['price_override']) && $option['price_override'] !== null
                                                   ? number_format(((int) $option['price_override']) / 100, 2, '.', '')
                                                   : '') ?>">
                                    </td>
                                    <td>
                                        <input type="checkbox" name="options[<?= esc($templateId) ?>][is_default]" value="1"
                                            <?= ($option !== null && (bool) ($option['is_default'] ?? false)) ? 'checked' : '' ?>>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>

                    <button type="submit" class="fm-btn">Save pricing</button>
                </form>
            </section>
        <?php endif; ?>
    <?php endif; ?>

    <p><a class="fm-btn fm-btn--ghost" href="/creator/products">Back to your products</a></p>
</section>
<?= $this->endSection() ?>
