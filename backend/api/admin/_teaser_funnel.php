<?php
// Admin › Launch Season › Teaser: the daily funnel (2026-12-12, owner). Included by contest.php ($url, $esc in scope).
?>
  <?php
    // The teaser funnel per UTC day (2026-12-12, owner): yesterday by default, the last 7 days and today so far.
    $days = array_map(fn ($i) => gmdate('Y-m-d', strtotime("-{$i} day")), range(0, 7));
    $day = in_array($_GET['day'] ?? '', $days, true) ? (string) $_GET['day'] : $days[1];
    $fn = TeaserFunnel::day($day);
    $pct = fn (int $n, int $base) => $base > 0 ? ' <span class="ls-muted">' . round(100 * $n / $base) . '%</span>' : '';
  ?>
  <h3 style="margin:0 0 6px">Funnel</h3>
  <p class="ls-muted" style="margin:0 0 10px">The number to judge a campaign on: accounts created in the app. Installs and accounts have no campaign source until the web guess carries into the app: they count per country, and under "<?= $esc(TeaserFunnel::NO_SOURCE) ?>" in the other tables. /join and the web Trip page, people per step, one UTC day, from PostHog (internal and test accounts out). Steps are counted per person, each in its own column, not as a strict sequence: someone can tap the store without guessing. Percentages are of "Viewed". "Median s" = median seconds on the page of those who guessed (from 2026-12-12). Errors = /join error reports (join_error).</p>
  <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px">
    <?php foreach ($days as $i => $d): ?>
      <a class="btn btn-sm <?= $d === $day ? 'btn-primary' : 'btn-secondary' ?>" href="<?= $esc($url('teaser', ['day' => $d])) ?>"><?= $esc($i === 0 ? 'Today so far' : ($i === 1 ? 'Yesterday' : date('D j M', strtotime($d)))) ?></a>
    <?php endforeach; ?>
  </div>
  <?php if (isset($fn['error'])): ?>
    <div class="flash flash-error"><?= $esc($fn['error']) ?></div>
  <?php else: ?>
    <?php foreach (TeaserFunnel::DIMS as $dim => $dimLabel): $rows = $fn['dims'][$dim]; ?>
      <h3 style="margin:18px 0 8px"><?= $esc($dimLabel) ?></h3>
      <div class="table-wrapper"><table>
        <thead><tr><th><?= $esc($dimLabel) ?></th><?php foreach (TeaserFunnel::STEPS + TeaserFunnel::APP_STEPS as $label): ?><th style="text-align:right"><?= $esc($label) ?></th><?php endforeach; ?><th style="text-align:right">Median s</th><th style="text-align:right">Errors</th></tr></thead>
        <tbody>
        <?php foreach (array_merge($rows, [$fn['total']]) as $r): $all = $r['k'] === 'All' && $r === $fn['total']; ?>
          <tr<?= $all ? ' style="font-weight:800;border-top:2px solid var(--line)"' : '' ?>><td><?= $esc($r['k']) ?></td>
            <?php foreach (array_keys(TeaserFunnel::STEPS + TeaserFunnel::APP_STEPS) as $st): ?><td style="text-align:right"><?= (int) $r[$st] ?><?= !in_array($st, ['viewed', 'installs', 'accounts'], true) ? $pct((int) $r[$st], (int) $r['viewed']) : '' ?></td><?php endforeach; ?>
            <td style="text-align:right"><?= $r['median_s'] === null ? '–' : (int) $r['median_s'] ?></td><td style="text-align:right"><?= (int) $r['errors'] ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endforeach; ?>
  <?php endif; ?>

  <hr style="margin:24px 0;border:0;border-top:1px solid var(--line)">
