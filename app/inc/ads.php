<?php
/* ---------- Ad placements managed from Admin → Ads ---------- */
function ad_placements(): array {
  return ['home_top' => 'Home — below categories', 'home_middle' => 'Home — after Latest Stories', 'home_bottom' => 'Home — above newsletter',
    'blog_top' => 'Blog / category / search — top', 'post_top' => 'Post — below title', 'post_middle' => 'Post — middle of article',
    'post_bottom' => 'Post — end of article', 'sidebar' => 'Post sidebar — top'];
}
function ads_schema(): void {
  static $done; if ($done) return; $done = true;
  db()->exec("CREATE TABLE IF NOT EXISTS ads (id INTEGER PRIMARY KEY, name TEXT NOT NULL, type TEXT DEFAULT 'image', image TEXT DEFAULT '', image_mobile TEXT DEFAULT '', alt TEXT DEFAULT '',
      link TEXT DEFAULT '', html TEXT DEFAULT '', placement TEXT NOT NULL, device TEXT DEFAULT 'all', active INTEGER DEFAULT 1, starts TEXT DEFAULT '', ends TEXT DEFAULT '',
      weight INTEGER DEFAULT 1, views INTEGER DEFAULT 0, clicks INTEGER DEFAULT 0, created_at TEXT NOT NULL);
    CREATE TABLE IF NOT EXISTS ad_stats (ad_id INTEGER, day TEXT, views INTEGER DEFAULT 0, clicks INTEGER DEFAULT 0, PRIMARY KEY (ad_id, day));");
}
function is_bot(): bool { return (bool)preg_match('/bot|crawl|spider|slurp|preview|facebookexternalhit|headless/i', $_SERVER['HTTP_USER_AGENT'] ?? ''); }
function ad_count(int $id, string $field): void {
  if (is_staff() || is_bot()) return;
  db()->prepare("UPDATE ads SET $field=$field+1 WHERE id=?")->execute([$id]);
  db()->prepare("INSERT INTO ad_stats (ad_id, day, $field) VALUES (?,?,1) ON CONFLICT(ad_id, day) DO UPDATE SET $field=$field+1")->execute([$id, date('Y-m-d')]);
}
/** Render one ad for a placement (weighted random among active ads), counting the view. */
function ad_slot(string $place): string {
  ads_schema(); $today = date('Y-m-d');
  $st = db()->prepare("SELECT * FROM ads WHERE placement=? AND active=1 AND (starts='' OR starts<=?) AND (ends='' OR ends>=?)"); $st->execute([$place, $today, $today]);
  $ads = $st->fetchAll(); if (!$ads) return '';
  $pick = null; $sum = array_sum(array_map(fn($a) => max(1, (int)$a['weight']), $ads)); $r = random_int(1, $sum);
  foreach ($ads as $a) { $r -= max(1, (int)$a['weight']); if ($r <= 0) { $pick = $a; break; } }
  ad_count((int)$pick['id'], 'views');
  $cls = 'ad-slot ad-' . $place . ($pick['device'] !== 'all' ? ' only-' . $pick['device'] : '');
  if ($pick['type'] === 'html') return '<div class="' . $cls . '" data-ad-id="' . $pick['id'] . '"><span class="ad-label">Advertisement</span>' . $pick['html'] . '</div>';
  if (!$pick['image']) return '';
  $img = '<img src="' . e($pick['image']) . '" alt="' . e($pick['alt'] ?: $pick['name']) . '" loading="lazy">';
  if ($pick['image_mobile']) $img = '<picture><source media="(max-width:640px)" srcset="' . e($pick['image_mobile']) . '">' . $img . '</picture>';
  return '<div class="' . $cls . '"><span class="ad-label">Sponsored</span><a class="ad-link" href="/go/ad/' . $pick['id'] . '" target="_blank" rel="sponsored nofollow noopener" data-ad="' . e($pick['name']) . '">' . $img . '</a></div>';
}
/** Put the post_middle ad before the H2 closest to the middle of the article. */
function ad_in_middle(string $html): string {
  $ad = ad_slot('post_middle'); if ($ad === '') return $html;
  if (!preg_match_all('#<h2[\s>]#i', $html, $m, PREG_OFFSET_CAPTURE) || count($m[0]) < 3) return $html . $ad;
  $mid = strlen($html) / 2; $best = $m[0][1][1];
  foreach ($m[0] as [$t, $pos]) if ($pos > 0 && abs($pos - $mid) < abs($best - $mid)) $best = $pos;
  return substr($html, 0, $best) . $ad . substr($html, $best);
}
