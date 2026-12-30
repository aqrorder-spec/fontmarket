<?php

declare(strict_types=1);

/**
 * Admin umbrella dashboard view (PRD §6.14 ADM; REA-MAP §3 module 17).
 *
 * ViewModel arrays only; every output is escaped with esc(); no queries
 * or side effects happen here (see the NoSideEffectsInViewTest contract).
 *
 * Money values arrive as INT minor units (ADR-0010) and render as major
 * units via number_format(x / 100, 2) — 2-decimal currencies.
 *
 * @var array<string, array<string, mixed>> $tiles tile key => payload (a key is present ONLY when permitted)
 * @var array<string, bool>                 $flags dashboard permission => capability
 */
?>
<h1>Admin</h1>

<p><?= esc('Umbrella dashboard — tiles render only for permissions the actor holds.') ?></p>

<ul>
    <?php if ($flags[\Common\Authorization\Permissions::ADMIN_AUDIT_READ] ?? false): ?>
        <li><a href="<?= esc(route_to('admin-audit')) ?>">Audit viewer</a></li>
    <?php endif ?>
    <?php if ($flags[\Common\Authorization\Permissions::ADMIN_USERS_MANAGE] ?? false): ?>
        <li><a href="<?= esc(route_to('admin-users')) ?>">Users monitor</a></li>
    <?php endif ?>
</ul>

<?php if (isset($tiles['finance'])): ?>
    <h2><?= esc(sprintf('Finance since %s', (string) $tiles['finance']['window_start'])) ?></h2>

    <?php if ($tiles['finance']['totals'] === []): ?>
        <p>No ledger activity in the window.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Currency</th>
                    <th>Gross</th>
                    <th>Fees</th>
                    <th>Refunds</th>
                    <th>Adjustments</th>
                    <th>Payable</th>
                    <th>Paid out</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($tiles['finance']['totals'] as $row): ?>
                <tr>
                    <td><?= esc((string) $row['currency']) ?></td>
                    <?php
                    $fields = [
                        'gross_minor'     => 'Gross',
                        'fee_minor'       => 'Fees',
                        'refund_minor'    => 'Refunds',
                        'adjustment_minor' => 'Adjustments',
                        'payable_minor'   => 'Payable',
                        'payout_minor'    => 'Paid out',
                    ];
                    foreach (array_keys($fields) as $field): ?>
                        <td><?= esc(number_format(((int) $row[$field]) / 100, 2)) ?></td>
                    <?php endforeach ?>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
<?php endif ?>

<?php if (isset($tiles['analytics'])): ?>
    <h2><?= esc(sprintf('Analytics event counts since %s', (string) $tiles['analytics']['window_start'])) ?></h2>

    <?php if ($tiles['analytics']['counts'] === []): ?>
        <p>No analytics events recorded in the window.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th>Event</th><th>Count</th></tr>
            </thead>
            <tbody>
            <?php foreach ($tiles['analytics']['counts'] as $name => $count): ?>
                <tr>
                    <td><?= esc((string) $name) ?></td>
                    <td><?= esc(number_format((int) $count)) ?></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
<?php endif ?>

<?php if (isset($tiles['orders'])): ?>
    <h2>Orders</h2>

    <p>
        <?= esc(sprintf(
            '%s monitored orders total; %s on the latest page.',
            number_format((int) $tiles['orders']['total']),
            number_format((int) $tiles['orders']['recent']),
        )) ?>
    </p>
<?php endif ?>

<?php if (isset($tiles['payments'])): ?>
    <h2>Payment attempts</h2>

    <p>
        <?= esc(sprintf(
            '%s attempts total; %s most recent.',
            number_format((int) $tiles['payments']['total']),
            number_format((int) $tiles['payments']['recent']),
        )) ?>
    </p>
<?php endif ?>

<?php if (isset($tiles['users'])): ?>
    <h2>Users</h2>

    <p>
        <?= esc(sprintf(
            '%s accounts total; %s on the latest monitor page (the full monitor is one click away in the navigation above).',
            number_format((int) $tiles['users']['total']),
            number_format((int) $tiles['users']['recent']),
        )) ?>
    </p>
<?php endif ?>

<?php if (isset($tiles['moderation'])): ?>
    <h2>Moderation queue</h2>

    <p>
        <?= esc(sprintf('%s products awaiting moderator action.', number_format((int) $tiles['moderation']['total']))) ?>
    </p>
<?php endif ?>

<?php if (isset($tiles['audit'])): ?>
    <h2><?= esc(sprintf('Audit summary (last %d days)', \Modules\Admin\Config\AdminRules::ACTION_SUMMARY_WINDOW_DAYS)) ?></h2>

    <?php if ($tiles['audit']['summary'] === []): ?>
        <p>No audit entries in the window.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr><th>Action</th><th>Count</th></tr>
            </thead>
            <tbody>
            <?php foreach ($tiles['audit']['summary'] as $row): ?>
                <tr>
                    <td><?= esc((string) $row['action']) ?></td>
                    <td><?= esc(number_format((int) $row['count'])) ?></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
<?php endif ?>
