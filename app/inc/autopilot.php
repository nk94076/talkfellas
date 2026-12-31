<?php
/* =====================================================================
   Autopilot SEO Agent (suggests changes for approval) and
   Reviewer Agent (checks suggestions and approves the safe ones).
   ===================================================================== */

function autopilot_schema(): void {
  static $done; if ($done) return; $done = true;
  db()->exec("
    CREATE TABLE IF NOT EXISTS agent_changes (id INTEGER PRIMARY KEY, post_id INTEGER, kind TEXT, title TEXT, summary TEXT, before TEXT, after TEXT,
      score_before INTEGER, score_after INTEGER, post_updated_at TEXT, status TEXT DEFAULT 'pending', review_note TEXT DEFAULT '', decided_by TEXT DEFAULT '',
      created_at TEXT NOT NULL, decided_at TEXT DEFAULT '');
    CREATE INDEX IF NOT EXISTS ix_ac_status ON agent_changes(status, created_at);
    CREATE TABLE IF NOT EXISTS agent_runs (id INTEGER PRIMARY KEY, started_at TEXT, finished_at TEXT, log TEXT DEFAULT '', cost REAL DEFAULT 0, trigger TEXT DEFAULT 'cron');
    CREATE TABLE IF NOT EXISTS agent_keywords (id INTEGER PRIMARY KEY, keyword TEXT NOT NULL, notes TEXT DEFAULT '', aff_name TEXT DEFAULT '', aff_url TEXT DEFAULT '',
      category_id INTEGER, status TEXT DEFAULT 'queued', post_id INTEGER, created_at TEXT NOT NULL);
  ");
}
autopilot_schema();

const AGENT_FIELDS = ['intro', 'content', 'meta_title', 'meta_desc', 'excerpt', 'focus_kw'];
function agent_kinds(): array { return ['fix' => 'SEO fix', 'striking' => 'Push to page 1', 'decay' => 'Refresh (traffic drop)', 'ctr' => 'New title & meta', 'links' => 'Internal links', 'new' => 'New article']; }
function agent_spent_today(): float { return (float)db()->query("SELECT COALESCE(SUM(cost),0) FROM ai_usage WHERE action LIKE 'agent:%' AND date(created_at)=date('now','localtime')")->fetchColumn(); }
function agent_super_id(): int { return (int)db()->query("SELECT id FROM users WHERE role='superadmin' ORDER BY id LIMIT 1")->fetchColumn(); }
function agent_has_pending(int $pid): bool { $st = db()->prepare("SELECT COUNT(*) FROM agent_changes WHERE post_id=? AND status='pending'"); $st->execute([$pid]); return (bool)$st->fetchColumn(); }
function agent_recently_changed(int $pid, int $days = 14): bool {
  $st = db()->prepare("SELECT COUNT(*) FROM agent_changes WHERE post_id=? AND created_at >= datetime('now','localtime','-$days days')"); $st->execute([$pid]); return (bool)$st->fetchColumn();
}

/** Store a suggestion without touching the live post. */
function agent_suggest(array $p, string $kind, array $after, string $summary): int {
  $before = array_intersect_key($p, array_flip(AGENT_FIELDS));
  $after = array_intersect_key($after + $before, array_flip(AGENT_FIELDS));
  $sb = seo_check($p)['score']; $sa = seo_check(array_merge($p, $after))['score'];
  db()->prepare('INSERT INTO agent_changes (post_id, kind, title, summary, before, after, score_before, score_after, post_updated_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
    ->execute([$p['id'], $kind, $p['title'], $summary, json_encode($before, JSON_UNESCAPED_UNICODE), json_encode($after, JSON_UNESCAPED_UNICODE), $sb, $sa, $p['updated_at'], now()]);
  return (int)db()->lastInsertId();
}

/** Approve: apply the stored version to the post (old version kept for Undo). New drafts get published. */
function agent_approve(int $cid, string $by): array {
  $st = db()->prepare('SELECT * FROM agent_changes WHERE id=?'); $st->execute([$cid]); $c = $st->fetch();
  if (!$c || $c['status'] !== 'pending') return [false, 'This suggestion is no longer pending.'];
  $st = db()->prepare('SELECT * FROM posts WHERE id=?'); $st->execute([$c['post_id']]); $p = $st->fetch();
  if (!$p) { db()->prepare("UPDATE agent_changes SET status='rejected', review_note='Post was deleted', decided_at=? WHERE id=?")->execute([now(), $cid]); return [false, 'The post no longer exists.']; }
  if ($c['kind'] === 'new') {
    db()->prepare("UPDATE posts SET status='published', published_at=?, updated_at=? WHERE id=?")->execute([now(), now(), $p['id']]);
  } else {
    db()->prepare('UPDATE posts SET prev_version=? WHERE id=?')->execute([json_encode(array_intersect_key($p, array_flip(AGENT_FIELDS)) + ['at' => now()], JSON_UNESCAPED_UNICODE), $p['id']]);
    $a = json_decode($c['after'], true);
    db()->prepare('UPDATE posts SET intro=?, content=?, meta_title=?, meta_desc=?, excerpt=?, focus_kw=?, updated_at=? WHERE id=?')
      ->execute([$a['intro'] ?? $p['intro'], md_tables_to_html($a['content'] ?? $p['content']), $a['meta_title'] ?? $p['meta_title'], $a['meta_desc'] ?? $p['meta_desc'], $a['excerpt'] ?? $p['excerpt'], $a['focus_kw'] ?? $p['focus_kw'], now(), $p['id']]);
  }
  db()->prepare("UPDATE agent_changes SET status='approved', decided_by=?, decided_at=? WHERE id=?")->execute([$by, now(), $cid]);
  if (function_exists('indexnow_ping') && ($p['status'] === 'published' || $c['kind'] === 'new')) indexnow_ping(['/' . $p['slug']]);
  return [true, 'Approved and live ✓'];
}
function agent_reject(int $cid, string $by, string $note = ''): void {
  $st = db()->prepare('SELECT * FROM agent_changes WHERE id=?'); $st->execute([$cid]); $c = $st->fetch(); if (!$c || $c['status'] !== 'pending') return;
  if ($c['kind'] === 'new') db()->prepare("DELETE FROM posts WHERE id=? AND status='draft'")->execute([$c['post_id']]); // throw away the unpublished draft
  db()->prepare("UPDATE agent_changes SET status='rejected', decided_by=?, review_note=CASE WHEN ?<>'' THEN ? ELSE review_note END, decided_at=? WHERE id=?")->execute([$by, $note, $note, now(), $cid]);
}

/* ---------------- Autopilot run ---------------- */
function agent_run(string $trigger = 'cron', ?int $maxFixes = null, ?int $maxNew = null): array {
  @set_time_limit(1800); @ignore_user_abort(true);
  $lock = (int)s('agent_lock');
  if ($lock && $lock > time() - 1800) return [false, 'Another run is already in progress.'];
  db()->prepare("INSERT OR REPLACE INTO settings (k, v) VALUES ('agent_lock', ?)")->execute([(string)time()]);
  $super = agent_super_id(); $_SESSION['uid'] = $super; $GLOBALS['AI_ACTION_PREFIX'] = 'agent:';
  $log = []; $say = function ($m) use (&$log) { $log[] = date('H:i') . ' ' . $m; };
  $mark = (int)db()->query('SELECT COALESCE(MAX(id),0) FROM ai_usage')->fetchColumn();
  db()->prepare('INSERT INTO agent_runs (started_at, trigger) VALUES (?,?)')->execute([now(), $trigger]); $runId = (int)db()->lastInsertId();
  $budget = (float)s('agent_daily_budget'); $made = 0;
  $over = function () use ($budget, $say) { if ($budget > 0 && agent_spent_today() >= $budget) { $say('Daily budget reached ($' . number_format($budget, 2) . ') — stopping.'); return true; } return false; };
  try {
    if (s('ai_api_key') === '') { $say('No Claude API key — AI tasks skipped.'); }
    // 1. fresh Search Console data
    if (s('gsc_sa') !== '' && substr(s('gsc_synced_at'), 0, 10) !== date('Y-m-d')) { [$ok, $m] = gsc_sync(); $say('Search Console: ' . $m); }
    // 2. pick posts to improve
    $maxFixes = $maxFixes ?? (int)s('agent_max_fixes'); $cands = [];
    $eligible = function (?array $pp) { return $pp && $pp['status'] === 'published' && !agent_has_pending((int)$pp['id']) && !agent_recently_changed((int)$pp['id']); };
    if (s('gsc_synced_at')) {
      foreach (gsc_striking() as $r) if (($pp = page_post($r['page'])) && !isset($cands[$pp['id']])) $cands[$pp['id']] = 'striking';
      foreach (gsc_decay() as $r) if (($pp = page_post($r['page'])) && !isset($cands[$pp['id']])) $cands[$pp['id']] = 'decay';
      foreach (gsc_low_ctr() as $r) if (($pp = page_post($r['page'])) && !isset($cands[$pp['id']])) $cands[$pp['id']] = 'ctr';
    }
    $min = (int)s('agent_min_score');
    foreach (db()->query("SELECT * FROM posts WHERE type='post' AND status='published' AND agent_skip=0 ORDER BY published_at DESC")->fetchAll() as $pp)
      if (!isset($cands[$pp['id']]) && seo_check($pp)['score'] < $min) $cands[$pp['id']] = 'fix';
    $done = 0;
    foreach ($cands as $pid => $kind) {
      if ($done >= $maxFixes || s('ai_api_key') === '' || $over()) break;
      $st = db()->prepare('SELECT * FROM posts WHERE id=? AND agent_skip=0'); $st->execute([$pid]); $p = $st->fetch();
      if (!$eligible($p ?: null)) continue;
      if ($kind === 'ctr') {
        [$out, $err] = ai_ctr_rewrite($p);
        if ($err) { $say("CTR rewrite failed for “{$p['title']}”: $err"); continue; }
        agent_suggest($p, 'ctr', ['meta_title' => mb_substr(trim($out['meta_title'] ?? ''), 0, 70), 'meta_desc' => mb_substr(trim($out['meta_description'] ?? ''), 0, 170)], $out['why'] ?? 'More clickable title and description.');
      } else {
        $goal = '';
        if ($kind === 'striking' || $kind === 'decay') {
          $q = gsc_queries_for($p['slug'], 20); $ql = implode("\n", array_map(fn($r) => "- {$r['query']} ({$r['impressions']} impressions, avg position " . round($r['position'], 1) . ')', $q));
          $goal = $kind === 'striking' ? "This page ranks 8–20 for these queries. Push it onto page one by answering each clearly and using the main ones in headings:\n$ql"
                                       : "Traffic to this page dropped. Refresh it for " . date('Y') . ", add the newest information and questions people ask, keep answering:\n$ql";
        }
        [$out, $err] = ai_fix_post($p, json_decode((string)$p['ai_audit'], true) ?: [], $goal);
        if ($err) { $say("Update failed for “{$p['title']}”: $err"); continue; }
        $after = ['intro' => '', 'content' => md_tables_to_html($out['content_html']), 'meta_title' => mb_substr(trim($out['meta_title'] ?? $p['meta_title']), 0, 70),
          'meta_desc' => mb_substr(trim($out['meta_description'] ?? $p['meta_desc']), 0, 170), 'excerpt' => mb_substr(trim($out['excerpt'] ?? $p['excerpt']), 0, 300), 'focus_kw' => trim($out['focus_keyword'] ?? '') ?: $p['focus_kw']];
        agent_suggest($p, $kind, $after, implode(' · ', array_slice((array)($out['changes'] ?? []), 0, 6)) ?: 'SEO improvements.');
      }
      $done++; $made++; $say(agent_kinds()[$kind] . ": suggestion ready for “{$p['title']}”.");
    }
    // 3. internal links for posts that link out too little
    if (s('agent_links') === '1' && s('ai_api_key') !== '' && !$over()) {
      $host = preg_quote(parse_url(SITE_URL, PHP_URL_HOST), '#'); $n = 0;
      foreach (db()->query("SELECT * FROM posts WHERE type='post' AND status='published' AND agent_skip=0 ORDER BY RANDOM() LIMIT 40")->fetchAll() as $p) {
        if ($n >= 2 || $over()) break;
        if (preg_match_all('#href="(?:https?://' . $host . ')?/[a-z0-9-]+/?"#i', $p['intro'] . $p['content']) >= 2 || !$eligible($p)) continue;
        [$out, $err] = ai_link_suggest($p); if ($err || empty($out['links'])) continue;
        $content = $p['content']; $added = [];
        foreach ($out['links'] as $l) if (preg_match('#^/[a-z0-9-]+/?$#', $l['url'] ?? '') && !empty($l['anchor'])) { [$content, $ok] = insert_link($content, $l['anchor'], $l['url']); if ($ok) $added[] = "“{$l['anchor']}” → {$l['url']}"; }
        if ($added) { agent_suggest($p, 'links', ['content' => $content], 'Adds ' . count($added) . ' internal links: ' . implode(', ', $added)); $n++; $made++; $say("Internal links suggested for “{$p['title']}”."); }
      }
    }
    // 4. broken links (no AI)
    [$checked, $bad] = run_link_check(30); $say("Link check: $checked links checked, $bad broken.");
    // 5. new drafts from the keyword queue
    $maxNew = $maxNew ?? (int)s('agent_max_new');
    $queue = db()->query("SELECT * FROM agent_keywords WHERE status='queued' ORDER BY id LIMIT " . max(0, $maxNew))->fetchAll();
    foreach ($queue as $k) {
      if (s('ai_api_key') === '' || $over()) break;
      [$id, $score, $err] = ai_generate_post(['title' => '', 'keyword' => $k['keyword'], 'notes' => $k['notes'], 'aff_name' => $k['aff_name'], 'aff_url' => $k['aff_url'], 'words' => (int)s('ai_words'), 'category_id' => (int)$k['category_id'], 'research' => s('ai_research') === '1'], $super);
      if ($err) { $say("New article for “{$k['keyword']}” failed: $err"); db()->prepare("UPDATE agent_keywords SET status='failed' WHERE id=?")->execute([$k['id']]); continue; }
      db()->prepare("UPDATE agent_keywords SET status='done', post_id=? WHERE id=?")->execute([$id, $k['id']]);
      $st = db()->prepare('SELECT * FROM posts WHERE id=?'); $st->execute([$id]); $np = $st->fetch();
      db()->prepare('INSERT INTO agent_changes (post_id, kind, title, summary, before, after, score_before, score_after, post_updated_at, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id, 'new', $np['title'], "New draft for “{$k['keyword']}” (SEO score $score). Approving publishes it.", '{}', '{}', 0, $score, $np['updated_at'], now()]);
      $made++; $say("New draft written: “{$np['title']}”.");
    }
    // 6. let the reviewer agent decide on pending items
    if (s('reviewer_on') === '1' && s('ai_api_key') !== '') { [$ap, $held] = reviewer_run($say, $over); $say("Reviewer: $ap approved, $held left for you."); }
  } catch (Throwable $e) { $say('Error: ' . $e->getMessage()); }
  $cost = (float)db()->query("SELECT COALESCE(SUM(cost),0) FROM ai_usage WHERE action LIKE 'agent:%' AND id > $mark")->fetchColumn();
  db()->prepare('UPDATE agent_runs SET finished_at=?, log=?, cost=? WHERE id=?')->execute([now(), implode("\n", $log), $cost, $runId]);
  db()->exec("DELETE FROM settings WHERE k='agent_lock'"); unset($GLOBALS['AI_ACTION_PREFIX']);
  agent_maybe_email_report();
  return [true, "$made suggestion" . ($made === 1 ? '' : 's') . ' created. ' . end($log)];
}

/* ---------------- Reviewer agent ---------------- */
/** Deterministic safety checks before any AI judgement. Returns a list of problems (empty = passed). */
function reviewer_rules(array $c, array $p): array {
  $b = json_decode($c['before'], true) ?: []; $a = json_decode($c['after'], true) ?: [];
  $bh = ($b['intro'] ?? '') . ($b['content'] ?? ''); $ah = ($a['intro'] ?? '') . ($a['content'] ?? '');
  $bad = [];
  if ($c['post_updated_at'] && $p['updated_at'] !== $c['post_updated_at']) $bad[] = 'The post was edited by a person after this suggestion was made.';
  if ($c['kind'] === 'new') return $bad;
  if ((int)$c['score_after'] < (int)$c['score_before']) $bad[] = "SEO score would drop ({$c['score_before']} → {$c['score_after']}).";
  if ($c['kind'] !== 'ctr') {
    if (preg_match_all('#<img\b#i', $ah) < preg_match_all('#<img\b#i', $bh)) $bad[] = 'Images would be removed.';
    if (substr_count($ah, '{{aff}}') < substr_count($bh, '{{aff}}') || substr_count($ah, '{{cta}}') < substr_count($bh, '{{cta}}')) $bad[] = 'Affiliate links would be removed.';
    if (preg_match_all('#<table\b#i', $ah) < preg_match_all('#<table\b#i', $bh)) $bad[] = 'A table would be removed.';
    $wb = str_word_count(strip_tags($bh)); $wa = str_word_count(strip_tags($ah)); if ($wb > 300 && $wa < $wb * 0.8) $bad[] = "Article would shrink a lot ($wb → $wa words).";
    preg_match_all('#href="([^"]+)"#i', $bh, $lb); preg_match_all('#href="([^"]+)"#i', $ah, $la);
    $lost = array_diff(array_filter($lb[1], fn($u) => !str_starts_with($u, '/')), $la[1]); if ($lost) $bad[] = 'External links would be removed: ' . implode(', ', array_slice($lost, 0, 3));
  }
  return $bad;
}
function reviewer_ai(array $c, array $p): array {
  $b = json_decode($c['before'], true) ?: []; $a = json_decode($c['after'], true) ?: [];
  if ($c['kind'] === 'new') { $b = []; $a = array_intersect_key($p, array_flip(AGENT_FIELDS)); }
  $clip = fn($h) => mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags(str_replace(['</p>', '</h2>', '</h3>', '</li>', '</tr>'], "\n", (string)$h)))), 0, 14000);
  $prompt = "You are the final quality reviewer for an affiliate blog. Decide if this " . ($c['kind'] === 'new' ? 'new article is ready to publish' : 'suggested update should replace the live version') . ".\n" .
    "Reject if ANY of these is true: facts, prices, specs or claims changed or invented without support; important information from the old version lost; misleading, exaggerated or spammy wording; keyword stuffing; broken or nonsensical sentences; tone or language changed; content that could harm readers; not genuinely more helpful than the old version.\n\n" .
    ($b ? "OLD SEO title: " . ($b['meta_title'] ?? '') . "\nOLD meta description: " . ($b['meta_desc'] ?? '') . "\nOLD article:\n" . $clip(($b['intro'] ?? '') . ($b['content'] ?? '')) . "\n\n" : '') .
    "NEW SEO title: " . ($a['meta_title'] ?? '') . "\nNEW meta description: " . ($a['meta_desc'] ?? '') . "\nNEW article:\n" . $clip(($a['intro'] ?? '') . ($a['content'] ?? '')) . "\n\nThe author's summary of changes: {$c['summary']}\n\n" .
    'Return ONLY JSON: {"approve": true or false, "confidence": 0-100, "reason": "one or two sentences", "problems": ["..."]}';
  return ai_json('You are a careful, skeptical editor. When unsure, do not approve.', $prompt, 4000, 'medium', 'review');
}
/** Review every pending suggestion; approve the safe ones. Returns [approved, held]. */
function reviewer_run(?callable $say = null, ?callable $over = null): array {
  $say = $say ?? fn($m) => null; $ap = 0; $held = 0;
  $GLOBALS['AI_ACTION_PREFIX'] = 'agent:'; if (empty($_SESSION['uid'])) $_SESSION['uid'] = agent_super_id();
  foreach (db()->query("SELECT * FROM agent_changes WHERE status='pending' AND review_note NOT LIKE 'Reviewer held%' ORDER BY id")->fetchAll() as $c) {
    if ($over && $over()) break;
    $st = db()->prepare('SELECT * FROM posts WHERE id=?'); $st->execute([$c['post_id']]); $p = $st->fetch(); if (!$p) continue;
    if ($c['kind'] === 'new' && s('reviewer_publish_new') !== '1') continue; // new articles always wait for a person unless allowed
    $rules = reviewer_rules($c, $p);
    if ($rules) { db()->prepare('UPDATE agent_changes SET review_note=? WHERE id=?')->execute(['Reviewer held: ' . implode(' ', $rules), $c['id']]); $held++; continue; }
    [$r, $err] = reviewer_ai($c, $p);
    if ($err) { $say("Reviewer could not check “{$p['title']}”: $err"); continue; }
    if (!empty($r['approve']) && (int)($r['confidence'] ?? 0) >= 80) {
      db()->prepare('UPDATE agent_changes SET review_note=? WHERE id=?')->execute(['Reviewer approved (' . (int)$r['confidence'] . '% sure): ' . ($r['reason'] ?? ''), $c['id']]);
      agent_approve((int)$c['id'], 'Reviewer agent'); $ap++; $say("Reviewer approved and published: “{$p['title']}”.");
    } else {
      db()->prepare('UPDATE agent_changes SET review_note=? WHERE id=?')->execute(['Reviewer held (' . (int)($r['confidence'] ?? 0) . '% sure): ' . ($r['reason'] ?? '') . (empty($r['problems']) ? '' : ' — ' . implode('; ', array_slice($r['problems'], 0, 3))), $c['id']]);
      $held++;
    }
  }
  return [$ap, $held];
}

/* ---------------- Weekly email report ---------------- */
function agent_maybe_email_report(): void {
  $to = s('agent_report_email'); if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
  if (s('agent_report_week') === date('oW')) return;
  $rows = db()->query("SELECT kind, status, COUNT(*) n FROM agent_changes WHERE created_at >= datetime('now','localtime','-7 days') GROUP BY kind, status")->fetchAll();
  $cost = (float)db()->query("SELECT COALESCE(SUM(cost),0) FROM ai_usage WHERE action LIKE 'agent:%' AND created_at >= datetime('now','localtime','-7 days')")->fetchColumn();
  $pending = (int)db()->query("SELECT COUNT(*) FROM agent_changes WHERE status='pending'")->fetchColumn();
  $body = "Your SEO Autopilot — last 7 days\n\n";
  foreach ($rows as $r) $body .= '- ' . (agent_kinds()[$r['kind']] ?? $r['kind']) . " ({$r['status']}): {$r['n']}\n";
  $body .= "\nWaiting for your review: $pending\nAI cost: $" . number_format($cost, 2) . "\n\nReview: " . SITE_URL . "/admin/?a=autopilot\n";
  @mail($to, s('site_name') . ' — weekly SEO Autopilot report', $body, 'From: autopilot@' . parse_url(SITE_URL, PHP_URL_HOST));
  db()->prepare("INSERT OR REPLACE INTO settings (k, v) VALUES ('agent_report_week', ?)")->execute([date('oW')]);
}
