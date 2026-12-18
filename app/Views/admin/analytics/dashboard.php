<?php

declare(strict_types=1);

/**
 * Admin analytics dashboard view (ANA-004; PRD §6.12).
 *
 * ViewModel arrays only; every output is escaped with esc(); no queries
 * or side effects happen here (see the NoSideEffectsInViewTest contract).
 *
 * @var string                           $since      window start (Y-m-d)
 * @var int                              $window     window length in days
 * @var array<string, int>               $counts     event name → count
 * @var array<string, array<string, int>> $series    event name → day → count
 * @var array<int, int>                  $topActors  actor_id → count (ids only)
 */
?>
<h1>Analytics</h1>

<p>
    <?= esc(sprintf('Rolling window: %d days (since %s)', $window, $since)) ?>
</p>

<h2>Event counts</h2>

<?php if ($counts === []): ?>
    <p>No analytics events recorded yet.</p>
<?php else: ?>
    <table>
        <thead>
            <tr>
                <th>Event</th>
                <th>Count</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($counts as $name => $count): ?>
            <tr>
                <td><?= esc($name) ?></td>
                <td><?= esc((string) $count) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>

<?php foreach ($series as $name => $daily): ?>
    <h2><?= esc('Daily series: ' . $name) ?></h2>

    <?php if ($daily === []): ?>
        <p>No data recorded for this event yet.</p>
    <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>Day</th>
                    <th>Count</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($daily as $day => $count): ?>
                <tr>
                    <td><?= esc($day) ?></td>
                    <td><?= esc((string) $count) ?></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>
<?php endforeach ?>

<h2>Top buyers (payment.succeeded)</h2>

<?php if ($topActors === []): ?>
    <p>No actors recorded for this event yet.</p>
<?php else: ?>
    <table>
        <thead>
            <tr>
                <th>Actor</th>
                <th>Count</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($topActors as $actorId => $count): ?>
            <tr>
                <td><?= esc((string) $actorId) ?></td>
                <td><?= esc((string) $count) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>
