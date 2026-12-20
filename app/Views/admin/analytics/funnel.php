<?php

declare(strict_types=1);

/**
 * Admin funnel report view (Phase-6 "Analytics funnel dan report";
 * ANA-004).
 *
 * ViewModel arrays only; every output is escaped with esc(); no queries
 * or side effects happen here (see the NoSideEffectsInViewTest contract).
 *
 * Sessionless volume funnel (documented limitation): steps are §6.12
 * event volumes inside the window — ratios are stage-volume ratios, not
 * per-visitor cohorts, and are NOT clamped (a step may exceed its
 * predecessor; the report renders what the rows say).
 *
 * @var string                           $since            window start (Y-m-d)
 * @var int                              $window           window length in days
 * @var list<array<string, mixed>>       $steps            funnel steps
 * @var float                            $overall          overall conversion (0..n)
 * @var float|null                       $engagement       specimen interaction ratio
 * @var array<string, int>              $engagementCounts interacted + viewed totals
 * @var array<string, array<string, int>> $daily           event name → day → count
 * @var list<string>                     $stepNames        ordered step names
 */
?>
<h1>Funnel report</h1>

<p>
    <?= esc(sprintf('Rolling window: %d days (since %s)', $window, $since)) ?>
</p>

<h2>Conversion funnel</h2>

<table>
    <thead>
        <tr>
            <th>#</th>
            <th>Event</th>
            <th>Total</th>
            <th>% of entry</th>
            <th>Step → step</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($steps as $step): ?>
        <tr>
            <td><?= esc((string) $step['index']) ?></td>
            <td><?= esc((string) $step['name']) ?></td>
            <td><?= esc((string) $step['total']) ?></td>
            <td><?= esc(sprintf('%.2f%%', (float) $step['share_of_entry'] * 100)) ?></td>
            <td><?= $step['step_conversion'] === null ? '—' : esc(sprintf('%.2f%%', (float) $step['step_conversion'] * 100)) ?></td>
        </tr>
    <?php endforeach ?>
    </tbody>
</table>

<p>
    <?= esc(sprintf('Overall conversion (entry → final step): %.2f%%', (float) $overall * 100)) ?>
</p>

<h2>Engagement: specimen interaction rate</h2>

<?php if ($engagement === null): ?>
    <p>No product views recorded yet (ratio undefined).</p>
<?php else: ?>
    <p>
        <?= esc(sprintf(
            '%d specimen interactions over %d product views = %.2f%% (volume-based approximation of the PRD engagement KPI)',
            (int) $engagementCounts['interacted'],
            (int) $engagementCounts['viewed'],
            (float) $engagement * 100,
        )) ?>
    </p>
<?php endif ?>

<h2>Daily series per step</h2>

<?php if ($daily === []): ?>
    <p>No analytics events recorded for the funnel steps yet.</p>
<?php else: ?>
    <?php foreach ($stepNames as $name): ?>
        <h3><?= esc($name) ?></h3>

        <?php $series = $daily[$name] ?? [] ?>

        <?php if ($series === []): ?>
            <p>No data recorded for this step yet.</p>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>Day</th>
                        <th>Count</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($series as $day => $count): ?>
                    <tr>
                        <td><?= esc($day) ?></td>
                        <td><?= esc((string) $count) ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        <?php endif ?>
    <?php endforeach ?>
<?php endif ?>
