<?php
// Admin › Launch Season › Teaser: the daily funnel and its costs (2026-12-12, owner). Included by contest.php
// ($url, $esc in scope).
?>
  <?php
    // One UTC day: yesterday by default, the 6 days before and today so far.
    $days = array_map(fn ($i) => gmdate('Y-m-d', strtotime("-{$i} day")), range(0, 7));
    $day = in_array($_GET['day'] ?? '', $days, true) ? (string) $_GET['day'] : $days[1];
    $fn = TeaserFunnel::day($day);
    $pct = fn (int $n, int $base) => $base > 0 ? ' <span class="ls-muted">' . round(100 * $n / $base) . '%</span>' : '';
    try { $spend = TeaserFunnel::spend($day); $spendErr = null; } catch (\Throwable $e) { $spend = []; $spendErr = 'Spend not available (run php migrate.php): ' . $e->getMessage(); }
  ?>
  <h3 style="margin:0 0 6px">Funnel</h3>
  <p class="ls-muted" style="margin:0 0 10px">The number to judge a campaign on: <b>cost per account created in the app</b>. /join and the web Trip page, then the app; people per step, one UTC day, from PostHog (internal and test accounts out). Steps are counted per person, each in its own column, not as a strict sequence. Installs and accounts carry a source only when Play's install referrer names one (Android, from a campaign link); the rest sit under "<?= $esc(TeaserFunnel::NO_SOURCE) ?>". Percentages are of "Viewed". "Median s": median seconds on the page of those who guessed. Errors: /join error reports. Store app opened / not opened: after a store tap on /join, the page went to the background within 2 s (the store app opened), or it stayed visible or loaded the store's website inside the in-app browser (read them in the Browser table). Dead taps: taps on /join before a guess on no button or link (headline, pill, instruction, background), at most 3 a visit. Second launch: of that day's installs, those opened a second time since (a 2.2.2 store build runs the latest update only from its second launch; compare before and after 2.2.3). Bonuses granted: early guess bonuses granted that day (from the database, by the guess's campaign and country). The app's account sheet (since 2026-12-17): Sheet shown, Email submitted, Accounts unconfirmed (created on the address alone) and confirmed (a code), Confirmed later (the link or a code, that day), Not now at the email or the code step; Accounts · sheet or · email+password screen: where each account came from. After the account (since 2026-12-17): Celebration shown (the full screen after an account created from the sheet), then on it: Username changed, Notify tapped, Push allowed (yes to the system prompt; already on shows no button to tap), Play tapped (today's challenge), Share tapped (the invite card's "Share my invite link", since the invite bonus card), Closed, no action. What's Hilads shown (since 2026-12-19: the explainer screen, opened from the celebration, Settings or Today, at any time that day) and Play tapped from it (its "Play today's challenge"). Your own tests are left out: anyone who came through a link tagged utm_content=<?= $esc(implode(', ', TeaserFunnel::TEST_CONTENT)) ?>.</p>
  <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px">
    <?php foreach ($days as $i => $d): ?>
      <a class="btn btn-sm <?= $d === $day ? 'btn-primary' : 'btn-secondary' ?>" href="<?= $esc($url('teaser', ['day' => $d])) ?>"><?= $esc($i === 0 ? 'Today so far' : ($i === 1 ? 'Yesterday' : date('D j M', strtotime($d)))) ?></a>
    <?php endforeach; ?>
  </div>
  <?php if ($spendErr !== null): ?><div class="flash flash-error"><?= $esc($spendErr) ?></div><?php endif; ?>
  <?php if (isset($fn['error'])): ?>
    <div class="flash flash-error"><?= $esc($fn['error']) ?></div>
  <?php else: ?>
    <?php if (!empty($fn['warnings'])): ?>
      <?php // Setup checks (2026-12-17, owner): an ad reaching another country than its name, an Instagram ad mostly seen in Facebook's browser. ?>
      <div class="flash flash-error" style="margin-bottom:14px">
        <b>Check the ads' setup</b> (<?= (int) TeaserFunnel::CHECK_MIN_PEOPLE ?> people or more that day, from the people who viewed /join or Trip):
        <ul style="margin:6px 0 0;padding-left:18px">
        <?php foreach ($fn['warnings'] as $w): ?>
          <?php if ($w['kind'] === 'country'): ?>
            <li><b><?= $esc($w['source'] . ' · ' . $w['ad']) ?></b>: <?= (int) $w['n'] ?> of <?= (int) $w['people'] ?> people (<?= (int) $w['pct'] ?>%) in <?= $esc($w['top']) ?>, <?= (int) $w['in_expected'] ?> in <?= $esc($w['expected']) ?>, the country in its name. Check the ad set's locations.</li>
          <?php else: ?>
            <li><b><?= $esc($w['source'] . ' · ' . $w['ad']) ?></b>: <?= (int) $w['n'] ?> of <?= (int) $w['people'] ?> people (<?= (int) $w['pct'] ?>%) came through Facebook's browser, not Instagram's. Check the ad set's placements (Instagram only).</li>
          <?php endif; ?>
        <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
    <?php
      // Costs per source: the funnel's sources plus any source with spend but no visitors that day.
      $bySrc = [];
      foreach ($fn['dims']['source'] as $r) $bySrc[$r['k']] = $r;
      foreach ($spend as $src => $_) if (!isset($bySrc[$src])) $bySrc[$src] = ['k' => $src, 'guessed' => 0, 'store' => 0, 'installs' => 0, 'accounts' => 0];
      $tot = ['spend' => array_sum($spend), 'guessed' => 0, 'store' => 0, 'installs' => 0, 'accounts' => 0];
      foreach ($bySrc as $r) foreach (['guessed', 'store', 'installs', 'accounts'] as $k) $tot[$k] += (int) ($r[$k] ?? 0);
    ?>
    <h3 style="margin:18px 0 8px">Costs by source (<?= $esc(TeaserFunnel::CURRENCY) ?>)</h3>
    <div class="table-wrapper"><table>
      <thead><tr><th>Source</th><th style="text-align:right">Spend</th><th style="text-align:right">Guesses</th><th style="text-align:right">Store taps</th><th style="text-align:right">Installs</th><th style="text-align:right">Accounts</th><th style="text-align:right">Per guess</th><th style="text-align:right">Per install</th><th style="text-align:right">Per account</th></tr></thead>
      <tbody>
      <?php foreach (array_merge(array_values($bySrc), [['k' => 'All'] + $tot]) as $i => $r): $all = $i === count($bySrc); $c = $all ? $tot['spend'] : ($spend[$r['k']] ?? null); ?>
        <tr<?= $all ? ' style="font-weight:800;border-top:2px solid var(--line)"' : '' ?>><td><?= $esc($r['k']) ?></td>
          <td style="text-align:right"><?= $esc($c ? TeaserFunnel::money($c) : '–') ?></td>
          <td style="text-align:right"><?= (int) $r['guessed'] ?></td><td style="text-align:right"><?= (int) $r['store'] ?></td>
          <td style="text-align:right"><?= (int) $r['installs'] ?></td><td style="text-align:right"><?= (int) $r['accounts'] ?></td>
          <td style="text-align:right"><?= $esc(TeaserFunnel::money(TeaserFunnel::per($c, (int) $r['guessed']))) ?></td>
          <td style="text-align:right"><?= $esc(TeaserFunnel::money(TeaserFunnel::per($c, (int) $r['installs']))) ?></td>
          <td style="text-align:right;font-weight:800"><?= $esc(TeaserFunnel::money(TeaserFunnel::per($c, (int) $r['accounts']))) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <p class="ls-muted" style="margin:6px 0 0">The "All" costs divide all spend by all guesses, installs and accounts, sourced or not: until most installs carry a source, that is the number to read.</p>

    <?php foreach (TeaserFunnel::DIMS as $dim => $dimLabel): $rows = $fn['dims'][$dim]; ?>
      <h3 style="margin:18px 0 8px"><?= $esc($dimLabel) ?></h3>
      <div class="table-wrapper"><table>
        <thead><tr><th><?= $esc($dimLabel) ?></th><?php foreach (TeaserFunnel::STEPS + TeaserFunnel::APP_STEPS as $label): ?><th style="text-align:right"><?= $esc($label) ?></th><?php endforeach; ?><th style="text-align:right">Median s</th><th style="text-align:right">Errors</th><th style="text-align:right">Dead taps</th></tr></thead>
        <tbody>
        <?php foreach (array_merge($rows, [$fn['total']]) as $r): $all = $r['k'] === 'All' && $r === $fn['total']; ?>
          <tr<?= $all ? ' style="font-weight:800;border-top:2px solid var(--line)"' : '' ?>><td><?= $esc($r['k']) ?></td>
            <?php foreach (array_keys(TeaserFunnel::STEPS + TeaserFunnel::APP_STEPS) as $st): ?><td style="text-align:right"><?= (int) $r[$st] ?><?= $st !== 'viewed' && !isset(TeaserFunnel::APP_STEPS[$st]) ? $pct((int) $r[$st], (int) $r['viewed']) : '' ?></td><?php endforeach; ?>
            <td style="text-align:right"><?= $r['median_s'] === null ? '–' : (int) $r['median_s'] ?></td><td style="text-align:right"><?= (int) $r['errors'] ?></td><td style="text-align:right"><?= (int) ($r['dead'] ?? 0) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endforeach; ?>

    <?php // First launches (2026-12-17, owner): the store build's own code or a downloaded update, and the launch's wait. ?>
    <h3 style="margin:18px 0 8px">First launches</h3>
    <p class="ls-muted" style="margin:0 0 8px">Every new install's first launch that day, by platform, store version and country: whether it ran the code built into the store version or a downloaded update (2.2.4 waits up to 10 s for one, 2.2.3 up to 3 s, 2.2.2 builds never wait), and how long the launch took, update wait included (median, 90th percentile, from app code of 17 Dec on: "Measured" counts the launches that report it).</p>
    <?php if (empty($fn['launches'])): ?>
      <p class="ls-muted">No first launch that day.</p>
    <?php else: ?>
      <div class="table-wrapper"><table>
        <thead><tr><th>Platform</th><th>Version</th><th>Country</th><th style="text-align:right">First launches</th><th style="text-align:right">Store build's code</th><th style="text-align:right">Update</th><th style="text-align:right">Median ms</th><th style="text-align:right">90% ms</th><th style="text-align:right">Measured</th></tr></thead>
        <tbody>
        <?php foreach ($fn['launches'] as $l): ?>
          <tr><td><?= $esc($l['platform']) ?></td><td><?= $esc($l['version']) ?></td><td><?= $esc($l['country']) ?></td><td style="text-align:right"><?= (int) $l['launches'] ?></td>
            <td style="text-align:right"><?= (int) $l['built_in'] ?><?= $pct((int) $l['built_in'], (int) $l['launches']) ?></td><td style="text-align:right"><?= (int) $l['update'] ?></td>
            <td style="text-align:right"><?= $l['median_ms'] === null ? '–' : (int) $l['median_ms'] ?></td><td style="text-align:right"><?= $l['p90_ms'] === null ? '–' : (int) $l['p90_ms'] ?></td><td style="text-align:right"><?= (int) $l['measured'] ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
    <?php endif; ?>
  <?php endif; ?>

  <h3 style="margin:22px 0 6px">Spend on <?= $esc($day) ?></h3>
  <p class="ls-muted" style="margin:0 0 8px">One line per campaign source, the utm_source of its links (ig, fb, reddit, tiktok…), in <?= $esc(TeaserFunnel::CURRENCY) ?>. Clear an amount to remove it.</p>
  <form method="post" style="display:grid;grid-template-columns:repeat(2,minmax(0,220px));gap:6px 10px;align-items:center">
    <?= csrf_input() ?><input type="hidden" name="do" value="teaser_spend"><input type="hidden" name="day" value="<?= $esc($day) ?>">
    <?php
      $srcs = array_keys($spend);
      foreach (isset($fn['dims']['source']) ? $fn['dims']['source'] : [] as $r) {
          $k = (string) $r['k'];
          if ($k !== TeaserFunnel::NO_SOURCE && $k !== '(none)' && TeaserFunnel::cleanSource($k) !== null && !in_array($k, $srcs, true)) $srcs[] = $k;
      }
      $srcs = array_merge($srcs, ['', '']);
    ?>
    <?php foreach ($srcs as $src): ?>
      <input type="text" name="src[]" value="<?= $esc($src) ?>" placeholder="source (e.g. ig)" aria-label="Source" autocapitalize="none">
      <input type="text" name="amt[]" value="<?= isset($spend[$src]) ? $esc(number_format($spend[$src] / 100, 2, '.', '')) : '' ?>" placeholder="0.00" inputmode="decimal" aria-label="Amount for <?= $esc($src !== '' ? $src : 'a new source') ?>">
    <?php endforeach; ?>
    <div style="grid-column:1/-1"><button type="submit" class="btn btn-primary btn-sm">Save spend</button></div>
  </form>

  <hr style="margin:24px 0;border:0;border-top:1px solid var(--line)">
