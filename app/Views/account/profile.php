<?= $this->extend('layouts/public') ?>

<?php
/**
 * Account profile view (PRD §4.1 "Profile dan pengaturan akun").
 * ViewModel-only data: $title, $email, $groups, $displayName, $errors.
 * Read-only account facts + ONE editable field (display_name); groups are
 * capability-style badges from the request-scoped snapshot — no permission
 * computation happens here (RBAC-REQ-02, PRD §27.3).
 *
 * @var string $title
 * @var string $email
 * @var list<string> $groups
 * @var string $displayName
 * @var bool $emailVerified
 * @var array<string, string> $errors
 * @var list<\Common\Marketplace\NavigationEntry>|null $sellerNav MOM-04: the
 *      projected seller-area entries (null = not computed; [] = computed
 *      empty for this actor/mode — the section then stays hidden).
 */
?>
<?= $this->section('content') ?>
<div class="fm-account">
    <h1>Your account</h1>

    <?php if (session('error') !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert"><?= esc(session('error')) ?></div>
    <?php endif; ?>
    <?php if (session('message') !== null): ?>
        <div class="fm-alert fm-alert--success" role="status"><?= esc(session('message')) ?></div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <ul class="fm-errors" role="alert">
            <?php foreach ($errors as $message): ?>
                <li><?= esc($message) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <dl class="fm-account__facts">
        <dt>Email</dt>
        <dd><?= esc($email) ?></dd>

        <dt>Roles</dt>
        <dd class="fm-account__groups">
            <?php if ($groups === []): ?>
                <span class="fm-muted">No roles assigned.</span>
            <?php else: ?>
                <?php foreach ($groups as $group): ?>
                    <span class="fm-badge"><?= esc($group) ?></span>
                <?php endforeach; ?>
            <?php endif; ?>
        </dd>
    </dl>

    <?php if ($emailVerified): ?>
        <p class="fm-account__verified">Email address verified.</p>
    <?php else: ?>
        <p class="fm-muted">Email address not verified yet.</p>
        <form method="post" action="<?= esc(route_to('account-verify-resend')) ?>">
            <?= csrf_input() ?>
            <button type="submit" class="fm-btn fm-btn--secondary">Resend verification email</button>
        </form>
    <?php endif; ?>

    <?php if (($sellerNav ?? null) !== null && $sellerNav !== []): ?>
        <section class="fm-account__seller" aria-label="Creator area">
            <h2>Creator area</h2>
            <ul class="fm-account__seller-links">
                <?php foreach ($sellerNav as $entry): ?>
                    <li><a href="<?= esc($entry->href) ?>"><?= esc($entry->label) ?></a></li>
                <?php endforeach; ?>
            </ul>
        </section>
    <?php endif; ?>

    <form method="post" action="<?= esc(route_to('account-profile-update')) ?>">
        <?= csrf_input() ?>

        <label for="display_name">Display name</label>
        <input type="text" id="display_name" name="display_name" value="<?= old('display_name', $displayName) ?>"
               maxlength="100">

        <button type="submit" class="fm-btn fm-btn--primary">Save changes</button>
    </form>
</div>
<?= $this->endSection() ?>
