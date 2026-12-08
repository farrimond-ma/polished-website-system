<?php
/** Who is reading the website: AI assistants, AI crawlers and the search engines, from the logs. */
require __DIR__ . '/lib.php';
require_once __DIR__ . '/inc/crawlers.php';
require_login();
if (!is_admin()) { flash('That page is for administrators.'); redirect('index.php'); }

$files = crawler_log_files();
$report = $files ? crawler_report($files) : null;
$agents = crawler_agents();
$months = $report ? crawler_months($report) : [];
$peak = 1;
foreach ($months as $m) $peak = max($peak, $m['fetch'] + $m['crawler'], $m['search']);

layout_header('Website readers');
?>
<div class="page-head"><h1>Who is reading the website</h1></div>

<?php if (!$files): ?>
  <div class="card">
    <h2>No access logs found</h2>
    <p class="hint">Nothing was found in the usual places under <span class="mono"><?= e((string)(getenv('HOME') ?: '?')) ?></span>.
      On SiteGround the logs are normally under <span class="mono">~/logs/</span>. If they are somewhere else,
      tell me the path and I will point this at it. Running this page on a PC rather than the server will
      always land here, because the logs only exist on the server.</p>
    <h2 class="mt">Where it looked</h2>
    <p class="hint">So the right path can be read off this rather than guessed at again.</p>
    <?php $look = crawler_where_we_looked(); ?>
    <table class="grid small">
      <thead><tr><th>Folder</th><th>There?</th><th>What is in it</th></tr></thead>
      <tbody>
      <?php foreach ($look['places'] as $p): ?>
        <tr>
          <td class="mono" style="word-break:break-all"><?= e($p['path']) ?></td>
          <td><?= $p['exists'] ? ($p['readable'] ? 'yes' : 'no permission') : 'no' ?></td>
          <td class="sub" style="word-break:break-all"><?php
            if (!$p['entries']) { echo $p['readable'] ? '(empty)' : '—'; }
            else { echo e(implode(', ', array_map(fn($x) => $x['name'] . ($x['dir'] ? '/' : ''), $p['entries']))); }
          ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php else: ?>

  <div class="kpis">
    <div class="kpi"><strong><?= number_format(array_sum(array_map(fn($m) => $m['fetch'], $months))) ?></strong><span>Assistant fetches (a person asked)</span></div>
    <div class="kpi"><strong><?= number_format(array_sum(array_map(fn($m) => $m['crawler'], $months))) ?></strong><span>AI crawler visits</span></div>
    <div class="kpi"><strong><?= number_format(array_sum(array_map(fn($m) => $m['search'], $months))) ?></strong><span>Search engine visits</span></div>
    <div class="kpi"><strong><?= e((string)$report['first']) ?><br><?= e((string)$report['last']) ?></strong><span>Period covered</span></div>
  </div>

  <div class="card">
    <h2>Month by month</h2>
    <p class="hint">A <strong>fetch</strong> is an assistant opening a page because somebody asked it a question
      just then — the closest thing here to a potential customer. A <strong>crawler</strong> visit is an AI
      company reading the site to index or train on it: it shows the site is readable and being read, which is
      what has to happen first. Search engines are shown for scale.</p>
    <table class="grid small">
      <thead><tr><th>Month</th><th>Assistant fetches</th><th>AI crawlers</th><th>Search engines</th><th></th></tr></thead>
      <tbody>
      <?php if (!$months): ?><tr><td colspan="5" class="empty">No bot visits in the logs held.</td></tr><?php endif; ?>
      <?php foreach ($months as $m): $ai = $m['fetch'] + $m['crawler']; ?>
        <tr>
          <td class="mono"><?= e($m['month']) ?></td>
          <td><?= number_format($m['fetch']) ?></td>
          <td><?= number_format($m['crawler']) ?></td>
          <td><?= number_format($m['search']) ?></td>
          <td style="width:40%">
            <span style="display:inline-block;height:9px;border-radius:5px;background:#0b4fd0;width:<?= (int)round($ai / $peak * 100) ?>%"></span>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div class="cols">
    <div class="col">
      <div class="card">
        <h2>Which ones</h2>
        <table class="grid small">
          <thead><tr><th>Reader</th><th>Who</th><th>Visits</th></tr></thead>
          <tbody>
          <?php foreach ($report['by_bot'] as $key => $n): $a = $agents[$key]; ?>
            <tr>
              <td><?= e($a['name']) ?>
                <?php if ($a['kind'] === 'fetch'): ?><span class="pill replied">person asked</span><?php endif; ?></td>
              <td class="sub"><?= e($a['who']) ?></td>
              <td><?= number_format($n) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$report['by_bot']): ?><tr><td colspan="3" class="empty">None seen.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="col">
      <div class="card">
        <h2>Pages they went to</h2>
        <p class="hint">AI readers only, pages only: images, stylesheets and robots.txt are left out, because
          nobody was shown those. If the guides dominate this list, the content is doing its job.</p>
        <table class="grid small">
          <thead><tr><th>Page</th><th>Visits</th></tr></thead>
          <tbody>
          <?php foreach (array_slice($report['by_path'], 0, 25, true) as $path => $n): ?>
            <tr><td class="mono" style="word-break:break-all"><?= e($path) ?></td><td><?= number_format($n) ?></td></tr>
          <?php endforeach; ?>
          <?php if (!$report['by_path']): ?><tr><td colspan="2" class="empty">None seen.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <?php if ($report['by_missing']): ?>
    <div class="card">
      <h2>Pages they asked for and did not get</h2>
      <p class="hint">An AI reader came for these and was answered with an error. Each one is an appearance
        thrown away. Usually they are addresses from the old site that something still remembers, and the
        fix is a redirect to wherever the page went.</p>
      <table class="grid small">
        <thead><tr><th>Page</th><th>Times</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($report['by_missing'], 0, 25, true) as $path => $n): ?>
          <tr><td class="mono" style="word-break:break-all"><?= e($path) ?></td>
            <td><span class="pill replied"><?= number_format($n) ?></span></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>

  <div class="card">
    <h2>What this is counted from</h2>
    <p class="hint">
      <?= number_format($report['parsed']) ?> readable lines out of <?= number_format($report['lines']) ?>,
      from <?= count($report['files']) ?> log file(s).
      <?= $report['truncated'] ? ' Stopped at the line limit, so older entries are not included.' : '' ?>
      Logs are rotated and deleted after a while, so the earliest month shown is usually where the logs start,
      not where the traffic started.
    </p>
    <p class="hint">Both the website and the CRM keep logs on this account, so check the site column:
      the CRM's own lines are staff using it, not visitors.</p>
    <table class="grid small">
      <thead><tr><th>Site</th><th>File</th><th>Lines</th></tr></thead>
      <tbody>
      <?php foreach ($report['files'] as $f): ?>
        <tr>
          <td><?= e(crawler_site_of($f['file']) ?: '—') ?></td>
          <td class="mono" style="word-break:break-all"><?= e(basename($f['file'])) ?></td>
          <td><?= number_format($f['lines']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
<?php layout_footer(); ?>
