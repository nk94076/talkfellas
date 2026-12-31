<?php
/* SEO Autopilot + Reviewer — included from admin/index.php (admins; settings for the super admin). */
$apBy = $ME['name'] ?: $ME['username'];
if ($post && str_starts_with($a, 'ap-')) check_csrf();
if ($a === 'ap-approve' && $post) { [$ok, $m] = agent_approve((int)$_POST['id'], $apBy); go('a=autopilot', $m); }
if ($a === 'ap-reject' && $post) { agent_reject((int)$_POST['id'], $apBy, trim($_POST['note'] ?? '')); go('a=autopilot', 'Rejected — the live post was not changed.'); }
if ($a === 'ap-bulk' && $post) {
  $ids = array_map('intval', (array)($_POST['ids'] ?? [])); $n = 0;
  foreach ($ids as $cid) { if (($_POST['do'] ?? '') === 'approve') { [$ok] = agent_approve($cid, $apBy); $n += (int)$ok; } else { agent_reject($cid, $apBy); $n++; } }
  go('a=autopilot', "$n suggestion" . ($n === 1 ? '' : 's') . (($_POST['do'] ?? '') === 'approve' ? ' approved and live ✓' : ' rejected.'));
}
if ($a === 'ap-run' && $post) { [$ok, $m] = agent_run('manual', 1, (int)!empty($_POST['with_new'])); go('a=autopilot&tab=activity', ($ok ? 'Run finished: ' : '') . e($m)); }
if ($a === 'ap-review' && $post) { @set_time_limit(900); [$ap, $held] = reviewer_run(); unset($GLOBALS['AI_ACTION_PREFIX']); go('a=autopilot', "Reviewer agent: $ap approved and published, $held left for you."); }
if ($a === 'ap-kw-add' && $post) {
  $n = 0; foreach (preg_split('/\R/', (string)($_POST['keywords'] ?? '')) as $kw) { $kw = trim($kw); if ($kw === '') continue;
    db()->prepare('INSERT INTO agent_keywords (keyword, notes, aff_name, aff_url, category_id, created_at) VALUES (?,?,?,?,?,?)')->execute([mb_substr($kw, 0, 200), trim($_POST['notes'] ?? ''), trim($_POST['aff_name'] ?? ''), preg_match('#^https?://#', trim($_POST['aff_url'] ?? '')) ? trim($_POST['aff_url']) : '', ((int)($_POST['category_id'] ?? 0)) ?: null, now()]); $n++; }
  go('a=autopilot&tab=keywords', "$n keyword" . ($n === 1 ? '' : 's') . ' added to the queue.');
}
if ($a === 'ap-kw-del' && $post) { db()->prepare("DELETE FROM agent_keywords WHERE id=? AND status<>'done'")->execute([(int)$_POST['id']]); go('a=autopilot&tab=keywords', 'Removed.'); }
if ($a === 'ap-settings' && $post) {
  if (!$SUPER) go('a=autopilot', 'Only the super admin can change Autopilot settings.');
  $ins = db()->prepare('INSERT OR REPLACE INTO settings (k, v) VALUES (?,?)');
  foreach (['agent_on', 'agent_links', 'reviewer_on', 'reviewer_publish_new'] as $k) $ins->execute([$k, empty($_POST[$k]) ? '0' : '1']);
  $ins->execute(['agent_max_fixes', (string)max(0, min(20, (int)$_POST['agent_max_fixes']))]); $ins->execute(['agent_max_new', (string)max(0, min(10, (int)$_POST['agent_max_new']))]);
  $ins->execute(['agent_daily_budget', (string)max(0, round((float)$_POST['agent_daily_budget'], 2))]); $ins->execute(['agent_min_score', (string)max(0, min(100, (int)$_POST['agent_min_score']))]);
  $ins->execute(['agent_report_email', filter_var(trim($_POST['agent_report_email'] ?? ''), FILTER_VALIDATE_EMAIL) ?: '']);
  go('a=autopilot&tab=settings', 'Autopilot settings saved ✓');
}

function autopilot_view(): void {
  global $SUPER;
  $tab = in_array($_GET['tab'] ?? '', ['review', 'keywords', 'activity', 'settings'], true) ? $_GET['tab'] : 'review';
  $pending = db()->query("SELECT c.*, p.slug, p.status pstatus FROM agent_changes c LEFT JOIN posts p ON p.id=c.post_id WHERE c.status='pending' ORDER BY c.id DESC")->fetchAll();
  $kinds = agent_kinds(); $on = s('agent_on') === '1'; $rev = s('reviewer_on') === '1';
  $last = db()->query('SELECT * FROM agent_runs ORDER BY id DESC LIMIT 1')->fetch(); ?>
  <div class="page-head"><div><h1>SEO Autopilot</h1><p>Every day the agent finds what to improve and prepares the changes. Nothing goes live until it is approved — by you or by the Reviewer agent.</p></div>
    <div class="ap-status"><span class="dot <?= $on ? 'on' : '' ?>"></span> Autopilot <?= $on ? 'on' : 'off' ?> · Reviewer <?= $rev ? 'on' : 'off' ?><?= $last ? '<br><small class="muted">Last run ' . e(nice_date($last['started_at'], 'M j, g:i a')) . '</small>' : '' ?></div></div>
  <nav class="tabs"><a class="<?= $tab === 'review' ? 'on' : '' ?>" href="?a=autopilot">📝 Pending review (<?= count($pending) ?>)</a><a class="<?= $tab === 'keywords' ? 'on' : '' ?>" href="?a=autopilot&tab=keywords">🔑 Keyword queue</a><a class="<?= $tab === 'activity' ? 'on' : '' ?>" href="?a=autopilot&tab=activity">📜 Activity</a><a class="<?= $tab === 'settings' ? 'on' : '' ?>" href="?a=autopilot&tab=settings">⚙️ Settings</a></nav>
<?php if ($tab === 'review'): $busy = "onsubmit=\"var b=this.querySelector('button');b.disabled=true;b.textContent='Working…';\""; ?>
  <div class="ap-actions">
    <form method="post" action="?a=ap-run" <?= $busy ?>><?= csrf_field() ?><button class="button" <?= s('ai_api_key') ? '' : 'disabled' ?>>▶ Run agent now (1 fix)</button></form>
    <?php if ($pending): ?><form method="post" action="?a=ap-review" <?= $busy ?>><?= csrf_field() ?><button class="button" <?= s('ai_api_key') ? '' : 'disabled' ?>>🤖 Let Reviewer agent check all</button></form><?php endif; ?>
  </div>
  <?php if (!$pending): ?><div class="card empty"><span class="em-ic"><?= tf_icon('shield', 40) ?></span><b>Nothing waiting for review</b><p><?= $on ? 'The agent runs daily; new suggestions will appear here.' : 'Turn the Autopilot on in Settings, or click “Run agent now”.' ?></p></div>
  <?php else: ?><form method="post" action="?a=ap-bulk" id="bulk"><?= csrf_field() ?>
    <div class="bulk-bar"><label class="check"><input type="checkbox" onclick="document.querySelectorAll('.ap-pick').forEach(c=>c.checked=this.checked)"> Select all</label>
      <button class="button button-primary" name="do" value="approve" onclick="return confirm('Approve the selected suggestions and make them live?')">✓ Approve selected</button><button class="button" name="do" value="reject" onclick="return confirm('Reject the selected suggestions?')">✗ Reject selected</button></div></form>
    <?php foreach ($pending as $c): $b = json_decode($c['before'], true) ?: []; $af = json_decode($c['after'], true) ?: []; $stale = false;
      $cur = db()->query('SELECT updated_at FROM posts WHERE id=' . (int)$c['post_id'])->fetchColumn(); $stale = $c['kind'] !== 'new' && $cur && $cur !== $c['post_updated_at']; ?>
      <div class="ap-card">
        <div class="ap-head"><label class="check"><input type="checkbox" class="ap-pick" form="bulk" name="ids[]" value="<?= $c['id'] ?>"></label>
          <span class="pill kind-<?= e($c['kind']) ?>"><?= e($kinds[$c['kind']] ?? $c['kind']) ?></span><a class="row-title" href="?a=edit&id=<?= (int)$c['post_id'] ?>"><?= e($c['title']) ?></a>
          <span class="ap-score"><?= $c['kind'] === 'new' ? 'SEO ' . (int)$c['score_after'] : (int)$c['score_before'] . ' → <b>' . (int)$c['score_after'] . '</b>' ?></span><small class="muted"><?= e(nice_date($c['created_at'], 'M j, g:i a')) ?></small></div>
        <p class="ap-sum"><?= e($c['summary']) ?></p>
        <?php if ($c['kind'] === 'ctr' || ($b['meta_title'] ?? '') !== ($af['meta_title'] ?? '')): ?><div class="ap-diff"><div><small>Current title</small><p><?= e(($b['meta_title'] ?? '') ?: '—') ?></p><small>Current description</small><p><?= e(($b['meta_desc'] ?? '') ?: '—') ?></p></div><div class="new"><small>New title</small><p><?= e(($af['meta_title'] ?? '') ?: '—') ?></p><small>New description</small><p><?= e(($af['meta_desc'] ?? '') ?: '—') ?></p></div></div><?php endif; ?>
        <?php if ($c['review_note']): ?><div class="ap-note <?= str_starts_with($c['review_note'], 'Reviewer held') ? 'warn' : '' ?>">🤖 <?= e($c['review_note']) ?></div><?php endif; ?>
        <?php if ($stale): ?><div class="ap-note warn">⚠️ This post was edited after the suggestion was made. Approving replaces those edits.</div><?php endif; ?>
        <div class="ap-btns"><a class="button" href="/<?= e($c['slug']) ?>?preview_change=<?= $c['id'] ?>" target="_blank">👁 Preview</a>
          <form method="post" action="?a=ap-approve" <?= $stale ? 'onsubmit="return confirm(\'The post was edited after this suggestion. Replace it anyway?\')"' : '' ?>><?= csrf_field() ?><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="button button-primary">✓ Approve &amp; publish</button></form>
          <form method="post" action="?a=ap-reject" class="rej"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $c['id'] ?>"><input name="note" placeholder="Reason (optional)"><button class="button">✗ Reject</button></form></div>
      </div>
    <?php endforeach; endif; ?>
<?php elseif ($tab === 'keywords'): $kw = db()->query('SELECT k.*, p.title FROM agent_keywords k LEFT JOIN posts p ON p.id=k.post_id ORDER BY (k.status=\'queued\') DESC, k.id DESC LIMIT 200')->fetchAll(); ?>
  <div class="cols"><div><table class="wp-list-table"><thead><tr><th class="col-title">Keyword</th><th>Status</th><th>Article</th></tr></thead><tbody>
    <?php foreach ($kw as $k): ?><tr><td class="col-title"><b><?= e($k['keyword']) ?></b><?= $k['aff_name'] ? '<br><small class="muted">Offer: ' . e($k['aff_name']) . '</small>' : '' ?>
      <?php if ($k['status'] !== 'done'): ?><div class="row-actions"><form method="post" action="?a=ap-kw-del"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $k['id'] ?>"><button class="link trash">Remove</button></form></div><?php endif; ?></td>
      <td><span class="pill <?= $k['status'] === 'queued' ? 'sched' : '' ?>"><?= e($k['status']) ?></span></td><td><?= $k['post_id'] && $k['title'] ? '<a href="?a=edit&id=' . (int)$k['post_id'] . '">' . e($k['title']) . '</a>' : '—' ?></td></tr><?php endforeach;
    if (!$kw) echo '<tr><td colspan="3">No keywords yet — add some on the right. The agent writes ' . (int)s('agent_max_new') . ' per day.</td></tr>'; ?></tbody></table></div>
  <form method="post" action="?a=ap-kw-add" class="box"><?= csrf_field() ?><h3>Add keywords</h3><?= field('keywords', 'Keywords (one per line)', 'lines', '', 'each becomes one new draft') ?>
    <div class="g2"><?= field('aff_name', 'Offer name (optional)', 'text') ?><?= field('aff_url', 'Affiliate link (optional)', 'url') ?></div>
    <label>Category<select name="category_id"><option value="">— None —</option><?php foreach (categories() as $cat): ?><option value="<?= $cat['id'] ?>"><?= e($cat['name']) ?></option><?php endforeach; ?></select></label>
    <?= field('notes', 'Notes / facts for these articles (optional)', 'textarea') ?><button class="button button-primary block" style="margin-top:14px">Add to queue</button></form></div>
<?php elseif ($tab === 'activity'): $runs = db()->query('SELECT * FROM agent_runs ORDER BY id DESC LIMIT 30')->fetchAll();
  $hist = db()->query("SELECT * FROM agent_changes WHERE status<>'pending' ORDER BY decided_at DESC LIMIT 50")->fetchAll(); ?>
  <div class="dash eq">
    <div class="card"><div class="card-h"><?= tf_icon('clock', 22) ?><div><h2>Runs</h2><small>Today's agent spend: $<?= number_format(agent_spent_today(), 2) ?> of $<?= number_format((float)s('agent_daily_budget'), 2) ?></small></div></div>
      <?php foreach ($runs as $r): ?><details class="run"><summary><b><?= e(nice_date($r['started_at'], 'M j, g:i a')) ?></b> · <?= e($r['trigger']) ?> · $<?= number_format((float)$r['cost'], 2) ?><?= $r['finished_at'] ? '' : ' · running…' ?></summary><pre><?= e($r['log'] ?: '—') ?></pre></details><?php endforeach; if (!$runs) echo '<p class="muted">No runs yet.</p>'; ?></div>
    <div class="card"><div class="card-h"><?= tf_icon('shield', 22) ?><div><h2>Decisions</h2></div></div>
      <table class="wp-list-table"><thead><tr><th>Post</th><th>Change</th><th>Result</th><th>By</th></tr></thead><tbody>
      <?php foreach ($hist as $h): ?><tr><td><a href="?a=edit&id=<?= (int)$h['post_id'] ?>"><?= e(mb_strimwidth($h['title'], 0, 50, '…')) ?></a></td><td><small><?= e(agent_kinds()[$h['kind']] ?? $h['kind']) ?></small></td>
        <td><span class="pill <?= $h['status'] === 'approved' ? '' : 'sched' ?>"><?= e($h['status']) ?></span></td><td><small><?= e($h['decided_by']) ?><br><?= e(nice_date($h['decided_at'], 'M j')) ?></small></td></tr><?php endforeach; if (!$hist) echo '<tr><td colspan="4">No decisions yet.</td></tr>'; ?></tbody></table></div>
  </div>
<?php else: ?>
  <form method="post" action="?a=ap-settings" class="box settings"><?= csrf_field() ?><?php $dis = $SUPER ? '' : 'disabled'; ?>
    <?php if (!$SUPER): ?><p class="muted">Only the super admin can change these settings.</p><?php endif; ?>
    <h3>🛠 Autopilot agent</h3>
    <label class="check"><input type="checkbox" name="agent_on" value="1" <?= s('agent_on') === '1' ? 'checked' : '' ?> <?= $dis ?>> Run every day (needs the cron line below)</label>
    <div class="g2"><?= str_replace('<input', '<input ' . $dis, field('agent_max_fixes', 'Post updates per day', 'number', s('agent_max_fixes'), 'SEO fixes, refreshes, title rewrites')) ?><?= str_replace('<input', '<input ' . $dis, field('agent_max_new', 'New articles per day', 'number', s('agent_max_new'), 'from the keyword queue')) ?></div>
    <div class="g2"><?= str_replace('<input', '<input ' . $dis, field('agent_daily_budget', 'Daily AI budget ($)', 'number', s('agent_daily_budget'), 'agent stops when reached')) ?><?= str_replace('<input', '<input ' . $dis, field('agent_min_score', 'Fix posts scoring below', 'number', s('agent_min_score'))) ?></div>
    <label class="check"><input type="checkbox" name="agent_links" value="1" <?= s('agent_links') === '1' ? 'checked' : '' ?> <?= $dis ?>> Suggest internal links for posts that have fewer than 2</label>
    <?= str_replace('<input', '<input ' . $dis, field('agent_report_email', 'Weekly report email (optional)', 'email', s('agent_report_email'), 'needs working mail on the server')) ?>
    <h3 style="margin-top:22px">🤖 Reviewer agent</h3>
    <label class="check"><input type="checkbox" name="reviewer_on" value="1" <?= s('reviewer_on') === '1' ? 'checked' : '' ?> <?= $dis ?>> After each run, review pending updates and approve + publish the safe ones</label>
    <label class="check"><input type="checkbox" name="reviewer_publish_new" value="1" <?= s('reviewer_publish_new') === '1' ? 'checked' : '' ?> <?= $dis ?>> Also let it publish brand-new articles (not recommended — new articles should be read by a person)</label>
    <p class="muted">The Reviewer only approves when every safety rule passes (SEO score not lower; no images, affiliate links, tables or external links removed; article not much shorter; no human edits since) <b>and</b> the AI is at least 80% sure it is accurate and more helpful. Everything else stays here for you, with the reason.</p>
    <?php if ($SUPER): ?><button class="button button-primary" style="margin-top:14px">Save settings</button><?php endif; ?>
  </form>
  <div class="howto-box"><b>Cron (run once a day at 2:15 am):</b> on the server run <code>crontab -u talkfellas -e</code> and add this line:<br><code>15 2 * * * php /home/talkfellas/htdocs/talkfellas.com/inc/cron-agent.php >> /home/talkfellas/logs/autopilot.log 2>&1</code></div>
<?php endif;
}
