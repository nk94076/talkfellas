<?php
/* SEO Agents — included from admin/index.php. $a, $post, $uid, $ROLE are in scope. */

function post_by_id(int $id): array { $st = db()->prepare('SELECT * FROM posts WHERE id=?'); $st->execute([$id]); return $st->fetch() ?: go('a=agents', 'Post not found.'); }
function backup_post(array $p): void {
  db()->prepare('UPDATE posts SET prev_version=? WHERE id=?')->execute([json_encode(['intro' => $p['intro'], 'content' => $p['content'], 'meta_title' => $p['meta_title'], 'meta_desc' => $p['meta_desc'], 'excerpt' => $p['excerpt'], 'focus_kw' => $p['focus_kw'], 'at' => now()], JSON_UNESCAPED_UNICODE), $p['id']]);
}
function link_usage(int $mark, int $postId): void { global $uid; db()->prepare('UPDATE ai_usage SET post_id=? WHERE id>? AND user_id=? AND post_id IS NULL')->execute([$postId, $mark, $uid]); }
function usage_mark(): int { return (int)db()->query('SELECT COALESCE(MAX(id),0) FROM ai_usage')->fetchColumn(); }

/* ---------------- actions ---------------- */
if ($post && str_starts_with($a, 'ag-')) { check_csrf(); @set_time_limit(600); }
if ($a === 'ag-gsc-sync' && $post) {
  if (!in_array($ROLE, ['admin', 'superadmin'], true)) go('a=agents', 'Only administrators can sync Search Console.');
  [$ok, $msg] = gsc_sync(); go('a=agents&tab=gsc', ($ok ? 'Search Console synced ✓ ' : '<b>Sync failed:</b> ') . e($msg));
}
if ($a === 'ag-gsc-boost' && $post) { // striking distance / decay → AI update targeting real queries
  $p = post_by_id((int)$_POST['id']); $kind = $_POST['kind'] === 'decay' ? 'decay' : 'striking';
  $q = gsc_queries_for($p['slug'], 20); $ql = implode("\n", array_map(fn($r) => "- {$r['query']} ({$r['impressions']} impressions, avg position " . round($r['position'], 1) . ')', $q));
  $goal = $kind === 'striking'
    ? "This page ranks on positions 8–20 for the queries below. Push it onto page one: answer each of these queries clearly (add sections, FAQ entries or tables where needed), use the most important queries in headings, and make it the most complete answer.\nQueries:\n$ql"
    : "This page's Google traffic dropped. Refresh it: update anything outdated for " . date('Y') . ", add the newest information and questions people ask, improve depth where competitors have likely overtaken it, and keep it answering these queries:\n$ql";
  $mark = usage_mark(); $before = seo_check($p)['score'];
  [$out, $err] = ai_fix_post($p, json_decode((string)$p['ai_audit'], true) ?: [], $goal);
  if ($err) go('a=agents&tab=gsc', '<b>AI error:</b> ' . e($err));
  $after = apply_fix($p, $out); link_usage($mark, (int)$p['id']);
  go('a=agents&tab=gsc', ($kind === 'striking' ? 'Optimised for striking-distance queries' : 'Refreshed') . " ✓ <a href=\"?a=edit&id={$p['id']}\">" . e($p['title']) . "</a> — score $before → $after. Review it, then click Update so Google sees the new date. <a href=\"?a=audit&id={$p['id']}#undo\">Undo</a>");
}
if ($a === 'ag-gsc-ctr' && $post) {
  $p = post_by_id((int)$_POST['id']); $mark = usage_mark();
  [$out, $err] = ai_ctr_rewrite($p); if ($err) go('a=agents&tab=gsc', '<b>AI error:</b> ' . e($err));
  backup_post($p);
  db()->prepare('UPDATE posts SET meta_title=?, meta_desc=?, updated_at=? WHERE id=?')->execute([mb_substr(trim($out['meta_title'] ?? $p['meta_title']), 0, 70), mb_substr(trim($out['meta_description'] ?? $p['meta_desc']), 0, 170), now(), $p['id']]);
  link_usage($mark, (int)$p['id']);
  go('a=agents&tab=gsc', 'New title & meta saved for <a href="?a=edit&id=' . $p['id'] . '">' . e($p['title']) . '</a>: “' . e($out['meta_title'] ?? '') . '” — ' . e($out['why'] ?? '') . " <a href=\"?a=audit&id={$p['id']}#undo\">Undo</a>");
}
if ($a === 'ag-cluster-plan' && $post) {
  $topic = trim($_POST['topic'] ?? ''); $n = max(5, min(30, (int)($_POST['n'] ?? 15))); if ($topic === '') go('a=agents&tab=clusters', 'Enter a topic.');
  [$out, $err] = ai_cluster_plan($topic, $n, !empty($_POST['research']) && ai_supports_web(s('ai_model')));
  if ($err || empty($out['articles'])) go('a=agents&tab=clusters', '<b>AI error:</b> ' . e($err ?: 'empty plan'));
  db()->prepare('INSERT INTO clusters (topic, plan, created_at) VALUES (?,?,?)')->execute([$topic, json_encode($out, JSON_UNESCAPED_UNICODE), now()]);
  go('a=agents&tab=clusters&c=' . db()->lastInsertId(), 'Cluster plan ready ✓ Write the pillar first, then the supporting articles.');
}
if ($a === 'ag-cluster-write' && $post) {
  $cid = (int)$_POST['c']; $idx = $_POST['idx'];
  $st = db()->prepare('SELECT * FROM clusters WHERE id=?'); $st->execute([$cid]); $c = $st->fetch() ?: go('a=agents&tab=clusters', 'Cluster not found.');
  $plan = json_decode($c['plan'], true); $item = $idx === 'pillar' ? $plan['pillar'] : ($plan['articles'][(int)$idx] ?? null); if (!$item) go("a=agents&tab=clusters&c=$cid", 'Item not found.');
  $pillarUrl = !empty($plan['pillar']['post_id']) ? '/' . db()->query('SELECT slug FROM posts WHERE id=' . (int)$plan['pillar']['post_id'])->fetchColumn() : '';
  $notes = "Part of a topic cluster on \"{$c['topic']}\". Search intent: " . ($item['intent'] ?? '') . ". Brief: " . ($item['brief'] ?? '') .
    ($idx === 'pillar' ? " This is the PILLAR guide: broad, complete, 2,500+ words, linking out to the supporting articles once they exist." : ($pillarUrl ? " Link to the pillar guide at $pillarUrl with natural anchor text." : ''));
  [$id, $score, $err] = ai_generate_post(['title' => $item['title'] ?? '', 'keyword' => $item['keyword'] ?? '', 'notes' => $notes, 'aff_url' => trim($_POST['aff_url'] ?? ''), 'aff_name' => trim($_POST['aff_name'] ?? ''),
    'words' => $idx === 'pillar' ? 2500 : (int)s('ai_words'), 'category_id' => (int)($_POST['category_id'] ?? 0), 'research' => s('ai_research') === '1'], $uid);
  if ($err) go("a=agents&tab=clusters&c=$cid", '<b>AI error:</b> ' . e($err));
  if ($idx === 'pillar') $plan['pillar']['post_id'] = $id; else $plan['articles'][(int)$idx]['post_id'] = $id;
  db()->prepare('UPDATE clusters SET plan=? WHERE id=?')->execute([json_encode($plan, JSON_UNESCAPED_UNICODE), $cid]);
  go("a=agents&tab=clusters&c=$cid", "Draft written ✓ <a href=\"?a=edit&id=$id\">" . e($item['title'] ?? '') . "</a> — SEO score $score/100.");
}
if ($a === 'ag-cluster-del' && $post) { db()->prepare('DELETE FROM clusters WHERE id=?')->execute([(int)$_POST['c']]); go('a=agents&tab=clusters', 'Cluster plan deleted (articles were kept).'); }
if ($a === 'ag-links-suggest' && $post) {
  $p = post_by_id((int)$_POST['id']); $mark = usage_mark();
  [$out, $err] = ai_link_suggest($p); if ($err) go('a=agents&tab=links', '<b>AI error:</b> ' . e($err));
  link_usage($mark, (int)$p['id']);
  $_SESSION['link_sugg'] = ['id' => $p['id'], 'links' => array_values(array_filter($out['links'] ?? [], fn($l) => !empty($l['anchor']) && preg_match('#^/[a-z0-9-]+/?$#', $l['url'] ?? '')))];
  go('a=agents&tab=links&id=' . $p['id']);
}
if ($a === 'ag-links-apply' && $post) {
  $p = post_by_id((int)$_POST['id']); $sug = $_SESSION['link_sugg']['links'] ?? []; $pick = array_map('intval', (array)($_POST['pick'] ?? []));
  backup_post($p); $intro = $p['intro']; $content = $p['content']; $done = 0;
  foreach ($pick as $i) if (isset($sug[$i])) { [$content, $ok] = insert_link($content, $sug[$i]['anchor'], $sug[$i]['url']); if (!$ok) [$intro, $ok] = insert_link($intro, $sug[$i]['anchor'], $sug[$i]['url']); $done += (int)$ok; }
  db()->prepare('UPDATE posts SET intro=?, content=?, updated_at=? WHERE id=?')->execute([$intro, $content, now(), $p['id']]); unset($_SESSION['link_sugg']);
  go('a=agents&tab=links', "$done internal link" . ($done === 1 ? '' : 's') . ' added to <a href="?a=edit&id=' . $p['id'] . '">' . e($p['title']) . "</a> ✓ <a href=\"?a=audit&id={$p['id']}#undo\">Undo</a>");
}
if ($a === 'ag-broken-run' && $post) { [$n, $bad] = run_link_check(30); go('a=agents&tab=broken', "Checked $n links — " . ($bad ? "<b>$bad broken</b>." : 'all fine ✓')); }
if ($a === 'ag-community' && $post) {
  $p = post_by_id((int)$_POST['id']); $mark = usage_mark();
  [$out, $err] = ai_community($p); if ($err) go('a=agents&tab=community', '<b>AI error:</b> ' . e($err));
  link_usage($mark, (int)$p['id']); $_SESSION['community'] = ['id' => $p['id'], 'title' => $p['title'], 'threads' => $out['threads'] ?? []];
  go('a=agents&tab=community');
}

/* ---------------- view ---------------- */
function agents_view(): void {
  global $ROLE, $uid;
  $tab = in_array($_GET['tab'] ?? '', ['gsc', 'clusters', 'links', 'broken', 'community'], true) ? $_GET['tab'] : 'gsc';
  $tabs = ['gsc' => '📈 Search Console', 'clusters' => '🧩 Topic Clusters', 'links' => '🔗 Internal Links', 'broken' => '🩺 Link Checker', 'community' => '💬 Community'];
  $posts = db()->query("SELECT id, title FROM posts WHERE type='post' ORDER BY published_at DESC")->fetchAll();
  $postSelect = fn($name = 'id') => '<select name="' . $name . '">' . implode('', array_map(fn($r) => '<option value="' . $r['id'] . '">' . e(mb_strimwidth($r['title'], 0, 80, '…')) . '</option>', $posts)) . '</select>';
  $hasKey = s('ai_api_key') !== ''; $dis = $hasKey ? '' : 'disabled title="Add the Claude API key in Settings"';
  $busy = "onsubmit=\"var b=this.querySelector('button');b.disabled=true;b.textContent='Working… up to 2 minutes';\""; ?>
  <div class="page-head"><div><h1>SEO Agents</h1><p>AI agents that use real data to help your posts rank — on Google and in AI answers.</p></div></div>
  <nav class="tabs"><?php foreach ($tabs as $k => $l): ?><a class="<?= $tab === $k ? 'on' : '' ?>" href="?a=agents&tab=<?= $k ?>"><?= $l ?></a><?php endforeach; ?></nav>
<?php if ($tab === 'gsc'):
  $synced = s('gsc_synced_at'); $connected = s('gsc_sa') !== ''; ?>
  <div class="card"><div class="card-h"><?= tf_icon('chart', 22) ?><div><h2>Google Search Console</h2><small><?= $synced ? 'Last synced ' . e(nice_date($synced, 'M j, g:i a')) . ' · last 28 days vs previous 28' : 'Not synced yet' ?></small></div>
    <?php if (in_array($ROLE, ['admin', 'superadmin'], true)): ?><?php if ($connected): ?><form method="post" action="?a=ag-gsc-sync" style="margin-left:auto" <?= $busy ?>><?= csrf_field() ?><button class="button button-primary">↻ Sync Search Console</button></form><?php else: ?><a class="button button-primary" style="margin-left:auto" href="?a=settings&tab=Search+Console+%26+Indexing">Connect Search Console</a><?php endif; endif; ?></div>
    <?php if (!$synced): ?><p class="muted">Connect Search Console to see which keywords you almost rank for, which pages lose clicks, and where two posts compete. <?= in_array($ROLE, ['admin', 'superadmin'], true) ? 'Steps are in Settings → Search Console & Indexing.' : 'Ask an administrator to connect it.' ?></p><?php endif; ?></div>
  <?php if ($synced): $strike = gsc_striking(); $low = gsc_low_ctr(); $can = gsc_cannibal(); $decay = gsc_decay();
    $byPage = []; foreach ($strike as $r) $byPage[$r['page']][] = $r; ?>
  <div class="card"><div class="card-h"><?= tf_icon('trophy', 22) ?><div><h2>Striking distance — almost on page 1</h2><small>Queries where you rank 8–20. A focused update can move them to page one.</small></div></div>
    <table class="wp-list-table"><thead><tr><th class="col-title">Page &amp; queries</th><th class="num">Impressions</th><th class="num">Avg pos.</th><th></th></tr></thead><tbody>
    <?php foreach (array_slice($byPage, 0, 25, true) as $page => $qs): $pp = page_post($page); ?><tr><td class="col-title"><b><?= $pp ? e($pp['title']) : e($page) ?></b><br><small><?= e(implode(' · ', array_map(fn($r) => $r['query'] . ' (#' . round($r['position']) . ')', array_slice($qs, 0, 5)))) ?></small></td>
      <td class="num"><?= array_sum(array_column($qs, 'impressions')) ?></td><td class="num"><?= round(array_sum(array_column($qs, 'position')) / count($qs), 1) ?></td>
      <td><?php if ($pp): ?><form method="post" action="?a=ag-gsc-boost" <?= $busy ?>><?= csrf_field() ?><input type="hidden" name="id" value="<?= $pp['id'] ?>"><input type="hidden" name="kind" value="striking"><button class="button" <?= $dis ?>>🚀 Optimise with AI</button></form><?php endif; ?></td></tr><?php endforeach; if (!$byPage) echo '<tr><td colspan="4">Nothing in striking distance right now.</td></tr>'; ?></tbody></table></div>
  <div class="dash eq">
    <div class="card"><div class="card-h"><?= tf_icon('search', 22) ?><div><h2>Low click-through</h2><small>Seen a lot, clicked little — rewrite the title &amp; meta.</small></div></div>
      <table class="wp-list-table"><thead><tr><th>Page</th><th class="num">Impr.</th><th class="num">CTR</th><th class="num">Pos.</th><th></th></tr></thead><tbody>
      <?php foreach (array_slice($low, 0, 20) as $r): $pp = page_post($r['page']); ?><tr><td><?= $pp ? e($pp['title']) : e($r['page']) ?></td><td class="num"><?= $r['impressions'] ?></td><td class="num"><?= round($r['ctr'] * 100, 1) ?>%<br><small class="muted">expect ~<?= round(expected_ctr($r['position']) * 100) ?>%</small></td><td class="num"><?= round($r['position'], 1) ?></td>
        <td><?php if ($pp): ?><form method="post" action="?a=ag-gsc-ctr" <?= $busy ?>><?= csrf_field() ?><input type="hidden" name="id" value="<?= $pp['id'] ?>"><button class="button" <?= $dis ?>>✍️ New title</button></form><?php endif; ?></td></tr><?php endforeach; if (!$low) echo '<tr><td colspan="5">No low-CTR pages found.</td></tr>'; ?></tbody></table></div>
    <div class="card"><div class="card-h"><?= tf_icon('clock', 22) ?><div><h2>Traffic decay</h2><small>Clicks fell 30%+ vs the previous 28 days.</small></div></div>
      <table class="wp-list-table"><thead><tr><th>Page</th><th class="num">Before</th><th class="num">Now</th><th></th></tr></thead><tbody>
      <?php foreach (array_slice($decay, 0, 20) as $r): $pp = page_post($r['page']); ?><tr><td><?= $pp ? e($pp['title']) : e($r['page']) ?></td><td class="num"><?= $r['prev'] ?></td><td class="num bad-t"><?= $r['cur'] ?> (−<?= $r['drop'] ?>%)</td>
        <td><?php if ($pp): ?><form method="post" action="?a=ag-gsc-boost" <?= $busy ?>><?= csrf_field() ?><input type="hidden" name="id" value="<?= $pp['id'] ?>"><input type="hidden" name="kind" value="decay"><button class="button" <?= $dis ?>>♻️ Refresh</button></form><?php endif; ?></td></tr><?php endforeach; if (!$decay) echo '<tr><td colspan="4">No pages are losing traffic. 🎉</td></tr>'; ?></tbody></table></div>
  </div>
  <div class="card"><div class="card-h"><?= tf_icon('users', 22) ?><div><h2>Keyword cannibalization</h2><small>Two or more of your pages compete for the same query. Merge them, or make each target a different intent and link between them.</small></div></div>
    <table class="wp-list-table"><thead><tr><th>Query</th><th>Competing pages (impressions · position)</th></tr></thead><tbody>
    <?php foreach (array_slice($can, 0, 25, true) as $qq => $rows): ?><tr><td><b><?= e($qq) ?></b></td><td><?php foreach ($rows as $r): $pp = page_post($r['page']); ?><div><?= $pp ? '<a href="?a=edit&id=' . $pp['id'] . '">' . e($pp['title']) . '</a>' : e($r['page']) ?> <small class="muted">· <?= $r['impressions'] ?> · #<?= round($r['position'], 1) ?></small></div><?php endforeach; ?></td></tr><?php endforeach; if (!$can) echo '<tr><td colspan="2">No cannibalization found.</td></tr>'; ?></tbody></table></div>
  <?php endif; ?>
<?php elseif ($tab === 'clusters'):
  $cid = (int)($_GET['c'] ?? 0); $list = db()->query('SELECT id, topic, created_at FROM clusters ORDER BY id DESC')->fetchAll(); ?>
  <div class="cols"><div>
  <?php if ($cid && ($c = db()->query('SELECT * FROM clusters WHERE id=' . $cid)->fetch())): $plan = json_decode($c['plan'], true);
    $items = array_merge([['pillar', $plan['pillar']]], array_map(null, array_keys($plan['articles']), $plan['articles']));
    $done = count(array_filter($items, fn($x) => !empty($x[1]['post_id']))); ?>
    <div class="card"><div class="card-h"><?= tf_icon('grid', 22) ?><div><h2><?= e($c['topic']) ?></h2><small><?= $done ?> of <?= count($items) ?> written</small></div><div class="prog"><span><i style="width:<?= round($done / max(1, count($items)) * 100) ?>%"></i></span></div></div>
      <details class="aff-defaults"><summary>Affiliate offer & category for new drafts (optional)</summary><div class="g2"><input form="cw" name="aff_name" placeholder="Brand name"><input form="cw" name="aff_url" placeholder="https://affiliate-link"></div><select form="cw" name="category_id"><option value="">— Category —</option><?php foreach (categories() as $cat): ?><option value="<?= $cat['id'] ?>"><?= e($cat['name']) ?></option><?php endforeach; ?></select></details>
      <table class="wp-list-table"><thead><tr><th class="col-title">Article</th><th>Keyword</th><th>Intent</th><th></th></tr></thead><tbody>
      <?php foreach ($items as [$idx, $it]): ?><tr><td class="col-title"><?= $idx === 'pillar' ? '<span class="pill">Pillar</span> ' : '' ?><b><?= e($it['title'] ?? '') ?></b><br><small class="muted"><?= e($it['brief'] ?? '') ?></small></td><td><small><?= e($it['keyword'] ?? '') ?></small></td><td><small><?= e($it['intent'] ?? '') ?></small></td>
        <td><?php if (!empty($it['post_id'])): ?><a class="button" href="?a=edit&id=<?= (int)$it['post_id'] ?>">✓ Open</a><?php else: ?><form method="post" action="?a=ag-cluster-write" <?= $busy ?> onsubmit="['aff_name','aff_url','category_id'].forEach(n=>{var s=document.querySelector('[form=cw][name='+n+']');if(s){var h=document.createElement('input');h.type='hidden';h.name=n;h.value=s.value;this.appendChild(h);}});"><?= csrf_field() ?><input type="hidden" name="c" value="<?= $cid ?>"><input type="hidden" name="idx" value="<?= $idx ?>"><button class="button button-primary" <?= $dis ?>>✍️ Write</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table>
      <form id="cw"></form>
      <form method="post" action="?a=ag-cluster-del" onsubmit="return confirm('Delete this plan? Written articles stay.')" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="c" value="<?= $cid ?>"><button class="link danger">Delete plan</button></form></div>
  <?php else: ?>
    <div class="card"><div class="card-h"><?= tf_icon('grid', 22) ?><div><h2>Plan a topic cluster</h2><small>One pillar guide + supporting articles that link together — how sites build topical authority.</small></div></div>
      <form method="post" action="?a=ag-cluster-plan" <?= $busy ?>><?= csrf_field() ?><?= field('topic', 'Main topic', 'text', '', 'e.g. prepaid SIM cards for travellers') ?><?= field('n', 'Supporting articles', 'number', '15') ?>
        <?php if (ai_supports_web(s('ai_model'))): ?><label class="check" style="margin-top:12px"><input type="checkbox" name="research" value="1" checked> 🔎 Research what ranks and what people ask</label><?php endif; ?>
        <button class="button button-primary" style="margin-top:14px" <?= $dis ?>>🧩 Create plan</button></form></div>
  <?php endif; ?></div>
  <div class="box"><h3>Your clusters</h3><?php foreach ($list as $l): ?><p><a href="?a=agents&tab=clusters&c=<?= $l['id'] ?>"><?= e($l['topic']) ?></a><br><small class="muted"><?= e(nice_date($l['created_at'])) ?></small></p><?php endforeach; if (!$list) echo '<p class="muted">No clusters yet.</p>'; ?><p><a href="?a=agents&tab=clusters">+ New cluster</a></p></div></div>
<?php elseif ($tab === 'links'):
  $in = inbound_links(); $orph = array_keys(array_filter($in, fn($n) => $n === 0)); $sug = $_SESSION['link_sugg'] ?? null; ?>
  <div class="dash eq">
    <div class="card"><div class="card-h"><?= tf_icon('arrow', 22) ?><div><h2>Suggest internal links</h2><small>AI finds phrases already in the article and links them to your related posts.</small></div></div>
      <form method="post" action="?a=ag-links-suggest" <?= $busy ?>><?= csrf_field() ?><label>Article</label><?= $postSelect() ?><button class="button button-primary" style="margin-top:12px" <?= $dis ?>>🔗 Suggest links</button></form>
      <?php if ($sug && (int)($_GET['id'] ?? 0) === (int)$sug['id']): ?>
        <form method="post" action="?a=ag-links-apply" style="margin-top:16px"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$sug['id'] ?>"><h3 class="h3">Suggestions</h3>
          <?php foreach ($sug['links'] as $i => $l): ?><label class="check sugg"><input type="checkbox" name="pick[]" value="<?= $i ?>" checked> <span>“<b><?= e($l['anchor']) ?></b>” → <code><?= e($l['url']) ?></code><br><small class="muted"><?= e($l['reason'] ?? '') ?></small></span></label><?php endforeach; ?>
          <?php if ($sug['links']): ?><button class="button button-primary" style="margin-top:10px">Add selected links</button><?php else: ?><p class="muted">No good link opportunities found.</p><?php endif; ?></form>
      <?php endif; ?></div>
    <div class="card"><div class="card-h"><?= tf_icon('shield', 22) ?><div><h2>Orphan pages (<?= count($orph) ?>)</h2><small>Published posts no other post links to — Google finds and values them less.</small></div></div>
      <ul class="plain"><?php foreach ($orph as $oid): $t = db()->query('SELECT title FROM posts WHERE id=' . (int)$oid)->fetchColumn(); ?><li>• <a href="?a=edit&id=<?= (int)$oid ?>"><?= e($t) ?></a></li><?php endforeach; if (!$orph) echo '<li>None — every post has at least one internal link. 🎉</li>'; ?></ul>
      <p class="muted">Fix: run “Suggest links” on related articles so they point here.</p></div>
  </div>
<?php elseif ($tab === 'broken'):
  $rows = db()->query('SELECT * FROM link_checks ORDER BY (status = 0 OR status >= 400) DESC, checked_at DESC')->fetchAll(); $bad = array_filter($rows, fn($r) => $r['status'] == 0 || $r['status'] >= 400); ?>
  <div class="card"><div class="card-h"><?= tf_icon('shield', 22) ?><div><h2>Broken &amp; affiliate link checker</h2><small><?= count($rows) ?> outbound links checked · <?= count($bad) ?> broken. Checks 30 links per run (oldest first).</small></div>
    <form method="post" action="?a=ag-broken-run" style="margin-left:auto" <?= $busy ?>><?= csrf_field() ?><button class="button button-primary">🩺 Check links</button></form></div>
    <table class="wp-list-table"><thead><tr><th>Link</th><th>Status</th><th>Used in</th><th>Checked</th></tr></thead><tbody>
    <?php foreach (array_slice($rows, 0, 200) as $r): $isBad = $r['status'] == 0 || $r['status'] >= 400; ?><tr><td><a href="<?= e($r['url']) ?>" target="_blank" rel="noopener"><?= e(mb_strimwidth($r['url'], 0, 70, '…')) ?></a><?= $r['final_url'] && $r['final_url'] !== $r['url'] ? '<br><small class="muted">→ ' . e(mb_strimwidth($r['final_url'], 0, 70, '…')) . '</small>' : '' ?></td>
      <td><span class="score sm <?= $isBad ? 'bad' : 'good' ?>"><?= $r['status'] ?: 'ERR' ?></span></td><td><?php foreach (array_filter(explode(',', $r['posts'])) as $pid): ?><a href="?a=edit&id=<?= (int)$pid ?>">#<?= (int)$pid ?></a> <?php endforeach; ?></td><td class="date"><?= e(nice_date($r['checked_at'], 'M j')) ?></td></tr><?php endforeach; if (!$rows) echo '<tr><td colspan="4">Not checked yet — click “Check links”.</td></tr>'; ?></tbody></table></div>
<?php elseif ($tab === 'community'): $cm = $_SESSION['community'] ?? null; ?>
  <div class="card"><div class="card-h"><?= tf_icon('users', 22) ?><div><h2>Community answers</h2><small>Finds real Reddit / Quora questions your article answers and drafts a genuinely helpful reply. You post it yourself — follow each community's rules.</small></div></div>
    <?php if (!ai_supports_web(s('ai_model'))): ?><p class="muted">This needs web search — choose Claude Opus or Sonnet in Settings → AI &amp; Tracking.</p><?php else: ?>
    <form method="post" action="?a=ag-community" <?= $busy ?>><?= csrf_field() ?><label>Article</label><?= $postSelect() ?><button class="button button-primary" style="margin-top:12px" <?= $dis ?>>💬 Find questions</button></form><?php endif; ?></div>
  <?php if ($cm): ?><div class="card"><div class="card-h"><?= tf_icon('send', 22) ?><div><h2>For: <?= e($cm['title']) ?></h2></div></div>
    <?php foreach ($cm['threads'] as $t): ?><div class="thread"><a href="<?= e(safe_url($t['url'] ?? '#')) ?>" target="_blank" rel="noopener"><b><?= e($t['title'] ?? $t['url'] ?? '') ?></b></a> <span class="pill"><?= e($t['platform'] ?? '') ?></span><p class="muted"><?= e($t['why'] ?? '') ?></p>
      <textarea rows="5" readonly onclick="this.select()"><?= e($t['reply'] ?? '') ?></textarea><button type="button" class="button" onclick="navigator.clipboard.writeText(this.previousElementSibling.value);this.textContent='✓ Copied'">Copy reply</button></div><?php endforeach; if (!$cm['threads']) echo '<p class="muted">No suitable threads found.</p>'; ?></div><?php endif; ?>
<?php endif;
}
