<?php
/* Ads manager — included from admin/index.php (administrators only). */
require_once dirname(__DIR__) . '/inc/ads.php';
ads_schema();

if ($a === 'ad-save' && $post) {
  check_csrf(); $id = (int)($_POST['id'] ?? 0);
  $type = ($_POST['type'] ?? '') === 'html' ? 'html' : 'image';
  $f = ['name' => trim($_POST['name'] ?? ''), 'type' => $type, 'image' => trim($_POST['image'] ?? ''), 'image_mobile' => trim($_POST['image_mobile'] ?? ''), 'alt' => trim($_POST['alt'] ?? ''),
    'link' => trim($_POST['link'] ?? ''), 'html' => $SUPER ? (string)($_POST['html'] ?? '') : '', 'placement' => array_key_exists($_POST['placement'] ?? '', ad_placements()) ? $_POST['placement'] : 'home_top',
    'device' => in_array($_POST['device'] ?? '', ['all', 'desktop', 'mobile'], true) ? $_POST['device'] : 'all', 'active' => (int)!empty($_POST['active']),
    'starts' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['starts'] ?? '') ? $_POST['starts'] : '', 'ends' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['ends'] ?? '') ? $_POST['ends'] : '',
    'weight' => max(1, min(10, (int)($_POST['weight'] ?? 1)))];
  if ($f['name'] === '') go('a=ads' . ($id ? "&id=$id" : ''), 'Give the ad a name.');
  if ($type === 'image' && ($f['image'] === '' || !preg_match('#^https?://#i', $f['link']))) go('a=ads' . ($id ? "&id=$id" : ''), 'An image ad needs an image and a link starting with https://');
  if ($type === 'html' && !$SUPER) go('a=ads', 'Only the super admin can add code (HTML) ads.');
  if ($type === 'html' && $id && !$SUPER) unset($f['html']);
  if ($id) { $set = implode(',', array_map(fn($k) => "$k=:$k", array_keys($f))); $f['id'] = $id; db()->prepare("UPDATE ads SET $set WHERE id=:id")->execute($f); }
  else { $f['created_at'] = now(); db()->prepare('INSERT INTO ads (' . implode(',', array_keys($f)) . ') VALUES (:' . implode(',:', array_keys($f)) . ')')->execute($f); }
  go('a=ads', 'Ad saved ✓');
}
if ($a === 'ad-toggle' && $post) { check_csrf(); db()->prepare('UPDATE ads SET active=1-active WHERE id=?')->execute([(int)$_POST['id']]); go('a=ads'); }
if ($a === 'ad-del' && $post) { check_csrf(); $id = (int)$_POST['id']; db()->prepare('DELETE FROM ads WHERE id=?')->execute([$id]); db()->prepare('DELETE FROM ad_stats WHERE ad_id=?')->execute([$id]); go('a=ads', 'Ad deleted.'); }

function ads_view(): void {
  global $SUPER;
  $places = ad_placements();
  $edit = isset($_GET['id']) ? db()->query('SELECT * FROM ads WHERE id=' . (int)$_GET['id'])->fetch() : null;
  $ad = $edit ?: ['id' => 0, 'name' => '', 'type' => 'image', 'image' => '', 'image_mobile' => '', 'alt' => '', 'link' => '', 'html' => '', 'placement' => 'home_top', 'device' => 'all', 'active' => 1, 'starts' => '', 'ends' => '', 'weight' => 1];
  $rows = db()->query("SELECT a.*, COALESCE((SELECT SUM(views) FROM ad_stats s WHERE s.ad_id=a.id AND s.day>=date('now','-30 days')),0) v30, COALESCE((SELECT SUM(clicks) FROM ad_stats s WHERE s.ad_id=a.id AND s.day>=date('now','-30 days')),0) c30 FROM ads a ORDER BY a.placement, a.id DESC")->fetchAll();
  $tv = array_sum(array_column($rows, 'v30')); $tc = array_sum(array_column($rows, 'c30')); $pct = fn($c, $v) => $v ? number_format($c / $v * 100, 2) . '%' : '—'; ?>
  <div class="page-head"><div><h1>Ads</h1><p>Banner ads on the home page, blog pages and posts. Views and clicks are counted automatically (your own visits are ignored).</p></div></div>
  <div class="stats"><div class="stat violet"><span class="st-ic"><?= tf_icon('grid', 22) ?></span><span><b><?= count(array_filter($rows, fn($r) => $r['active'])) ?></b><small>Active ads</small></span></div>
    <div class="stat blue"><span class="st-ic"><?= tf_icon('search', 22) ?></span><span><b><?= number_format($tv) ?></b><small>Views · 30 days</small></span></div>
    <div class="stat green"><span class="st-ic"><?= tf_icon('cart', 22) ?></span><span><b><?= number_format($tc) ?></b><small>Clicks · 30 days</small></span></div>
    <div class="stat amber"><span class="st-ic"><?= tf_icon('chart', 22) ?></span><span><b><?= $pct($tc, $tv) ?></b><small>Click-through rate</small></span></div></div>
  <div class="cols"><div>
    <table class="wp-list-table"><thead><tr><th class="col-title">Ad</th><th>Placement</th><th class="num">Views<br><small>30d / all</small></th><th class="num">Clicks<br><small>30d / all</small></th><th class="num">CTR</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($rows as $r): $live = $r['active'] && ($r['starts'] === '' || $r['starts'] <= date('Y-m-d')) && ($r['ends'] === '' || $r['ends'] >= date('Y-m-d')); ?><tr>
      <td class="col-title"><div class="ad-row"><?php if ($r['type'] === 'image' && $r['image']): ?><img src="<?= e($r['image']) ?>" alt=""><?php else: ?><span class="ad-code">&lt;/&gt;</span><?php endif; ?><div><strong><a class="row-title" href="?a=ads&id=<?= $r['id'] ?>"><?= e($r['name']) ?></a></strong><br><small class="muted"><?= e(mb_strimwidth($r['link'] ?: 'HTML code', 0, 50, '…')) ?><?= $r['device'] !== 'all' ? ' · ' . e($r['device']) . ' only' : '' ?></small>
        <div class="row-actions"><a href="?a=ads&id=<?= $r['id'] ?>">Edit</a> | <form method="post" action="?a=ad-toggle"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="link"><?= $r['active'] ? 'Pause' : 'Activate' ?></button></form> | <form method="post" action="?a=ad-del" onsubmit="return confirm('Delete this ad and its stats?')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="link trash">Delete</button></form></div></div></div></td>
      <td><small><?= e($places[$r['placement']] ?? $r['placement']) ?></small></td>
      <td class="num"><?= number_format($r['v30']) ?><br><small class="muted"><?= number_format($r['views']) ?></small></td><td class="num"><b><?= number_format($r['c30']) ?></b><br><small class="muted"><?= number_format($r['clicks']) ?></small></td>
      <td class="num"><?= $pct($r['c30'], $r['v30']) ?></td><td><span class="pill <?= $live ? '' : 'sched' ?>"><?= $live ? 'Live' : ($r['active'] ? 'Scheduled' : 'Paused') ?></span></td></tr><?php endforeach;
    if (!$rows) echo '<tr><td colspan="6">No ads yet — add your first one on the right.</td></tr>'; ?></tbody></table>
    <p class="muted">Clicks go through <code>/go/ad/ID</code> so they are counted even with ad blockers, and are also sent to Google Analytics 4 as the event <b>ad_click</b>. Recommended sizes: wide slots 1200×300 (mobile 600×400), sidebar 600×600.</p>
  </div>
  <form method="post" action="?a=ad-save" class="box" id="editor"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$ad['id'] ?>"><h3><?= $edit ? 'Edit ad' : 'Add New Ad' ?></h3>
    <?= field('name', 'Name (for you)', 'text', $ad['name'], 'e.g. Lycamobile December banner') ?>
    <label>Placement<select name="placement"><?php foreach ($places as $k => $l): ?><option value="<?= $k ?>" <?= $ad['placement'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label>Type<select name="type" onchange="document.querySelectorAll('.adt').forEach(x=>x.hidden=x.dataset.t!==this.value)"><option value="image">Image banner + link</option><?php if ($SUPER || $ad['type'] === 'html'): ?><option value="html" <?= $ad['type'] === 'html' ? 'selected' : '' ?>>HTML code (AdSense etc.)</option><?php endif; ?></select></label>
    <div class="adt" data-t="image" <?= $ad['type'] === 'image' ? '' : 'hidden' ?>>
      <?= field('image', 'Banner image', 'image', $ad['image']) ?><?= field('image_mobile', 'Mobile image (optional)', 'image', $ad['image_mobile']) ?>
      <?= field('link', 'Link (affiliate / advertiser URL)', 'url', $ad['link'], 'https://…') ?><?= field('alt', 'Alt text', 'text', $ad['alt']) ?></div>
    <div class="adt" data-t="html" <?= $ad['type'] === 'html' ? '' : 'hidden' ?>><?php if ($SUPER): ?><?= field('html', 'Ad code', 'code', $ad['html'], 'paste the code from AdSense or the ad network') ?><?php else: ?><p class="muted">Only the super admin can edit code ads.</p><?php endif; ?></div>
    <div class="g2"><label>Show on<select name="device"><?php foreach (['all' => 'All devices', 'desktop' => 'Desktop only', 'mobile' => 'Mobile only'] as $k => $l): ?><option value="<?= $k ?>" <?= $ad['device'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
      <?= field('weight', 'Rotation weight (1–10)', 'number', (string)$ad['weight'], 'when a slot has several ads') ?></div>
    <div class="g2"><?= field('starts', 'Start date (optional)', 'date', $ad['starts']) ?><?= field('ends', 'End date (optional)', 'date', $ad['ends']) ?></div>
    <label class="check" style="margin-top:12px"><input type="checkbox" name="active" value="1" <?= $ad['active'] ? 'checked' : '' ?>> Active</label>
    <button class="button button-primary block" style="margin-top:16px"><?= $edit ? 'Update Ad' : 'Add Ad' ?></button><?php if ($edit): ?><p><a href="?a=ads">+ Add new instead</a></p><?php endif; ?>
  </form></div>
  <script>window.PRODUCTS=null;</script><script src="/admin/editor.js?v=4"></script>
<?php }
