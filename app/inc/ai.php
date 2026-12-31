<?php
/* ---------- Claude API (raw HTTP, same as the rest of this PHP app) ---------- */
// USD per 1M tokens [input, output] — list prices; edit if Anthropic changes them
function ai_prices(): array { return ['claude-opus-5-5' => [4, 20], 'claude-sonnet-5-5' => [2, 10], 'claude-haiku-5-5' => [0.10, 0.50], 'claude-fable-5-2' => [8, 40], 'claude-opus-5' => [5, 25], 'claude-sonnet-5' => [2, 10]]; }
function ai_model_choices(): array {
  $names = ['claude-opus-5-5' => 'Claude Opus 5.5 — best quality (recommended)', 'claude-sonnet-5-5' => 'Claude Sonnet 5.5 — good quality, half the cost', 'claude-haiku-5-5' => 'Claude Haiku 5.5 — cheapest, basic quality',
    'claude-fable-5-2' => 'Claude Fable 5.2 — most powerful, most expensive', 'claude-opus-5' => 'Claude Opus 5 — previous Opus', 'claude-sonnet-5' => 'Claude Sonnet 5 — previous Sonnet'];
  $out = [];
  foreach (ai_prices() as $id => [$in, $o]) { $art = (1500 * $in + 6500 * $o) / 1e6; $out[$id] = ($names[$id] ?? $id) . sprintf(' · $%s / $%s per 1M tokens · ≈ $%s per article', rtrim(rtrim(number_format($in, 2), '0'), '.'), rtrim(rtrim(number_format($o, 2), '0'), '.'), number_format($art, $art < 0.01 ? 3 : 2)); }
  return $out;
}
function ai_log(string $action, string $model, array $u, bool $ok): void {
  [$pi, $po] = ai_prices()[$model] ?? [4, 20];
  $in = (int)($u['input_tokens'] ?? 0); $out = (int)($u['output_tokens'] ?? 0);
  $cw = (int)($u['cache_creation_input_tokens'] ?? 0); $cr = (int)($u['cache_read_input_tokens'] ?? 0);
  $cost = ($in * $pi + $cw * $pi * 1.25 + $cr * $pi * 0.1 + $out * $po) / 1e6 + (int)($u['server_tool_use']['web_search_requests'] ?? 0) * 0.01;
  db()->prepare('INSERT INTO ai_usage (user_id, action, model, input_tokens, output_tokens, cache_tokens, cost, ok, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute([(int)($_SESSION['uid'] ?? 0), $action, $model, $in + $cw + $cr, $out, $cw + $cr, $cost, (int)$ok, now()]);
  $GLOBALS['AI_LAST_USAGE_ID'] = (int)db()->lastInsertId();
}
/* ---------- Per-user AI budgets ---------- */
function ai_spent(int $uid, string $period = 'month'): float {
  $w = $period === 'total' ? '' : " AND strftime('%Y-%m', created_at) = strftime('%Y-%m','now','localtime')";
  $st = db()->prepare("SELECT COALESCE(SUM(cost),0) FROM ai_usage WHERE user_id=?$w"); $st->execute([$uid]); return (float)$st->fetchColumn();
}
function ai_budget(int $uid): array { // [limit (-1 = unlimited), spent, remaining, period]
  $st = db()->prepare('SELECT ai_limit, ai_period FROM users WHERE id=?'); $st->execute([$uid]); $u = $st->fetch() ?: ['ai_limit' => 0, 'ai_period' => 'month'];
  $lim = (float)$u['ai_limit']; $per = $u['ai_period'] ?: 'month'; $spent = ai_spent($uid, $per);
  return [$lim, $spent, $lim < 0 ? INF : max(0, $lim - $spent), $per];
}
function ai_estimate(string $action): float { // expected cost of one request, from recent history
  $st = db()->prepare("SELECT AVG(cost) FROM (SELECT cost FROM ai_usage WHERE action=? AND ok=1 ORDER BY id DESC LIMIT 20)"); $st->execute([$action]);
  $avg = (float)$st->fetchColumn(); $action = preg_replace('/^agent:/', '', $action); $def = ['review' => 0.05, 'write' => 0.18, 'fix' => 0.15, 'audit' => 0.06, 'cluster' => 0.08, 'community' => 0.08, 'links' => 0.03, 'ctr' => 0.02][$action] ?? 0.05;
  return round(max($avg, $def * 0.5) * 1.1, 3);
}
function ai_total_left(): float { // site-wide monthly cap (0 = none)
  $cap = (float)s('ai_total_budget'); if ($cap <= 0) return INF;
  $sp = (float)db()->query("SELECT COALESCE(SUM(cost),0) FROM ai_usage WHERE strftime('%Y-%m', created_at) = strftime('%Y-%m','now','localtime')")->fetchColumn();
  return max(0, $cap - $sp);
}
function ai_supports_web(string $model): bool { return (bool)preg_match('/^claude-(opus-5|sonnet-5|fable-5|opus-4-[678])/', $model); }
function ai_call(string $system, string $prompt, int $maxTokens = 16000, string $effort = 'medium', string $action = 'ai', int|bool $web = false): array { // $web: 1 = web search, 2 = web fetch (flags)
  $uid = (int)($_SESSION['uid'] ?? 0);
  [$lim, $spent, $left, $per] = ai_budget($uid);
  $need = ai_estimate($action);
  $action = ($GLOBALS['AI_ACTION_PREFIX'] ?? '') . $action; // e.g. agent:fix when the autopilot runs
  if ($left < $need) return [null, 'Not enough AI budget for this (about $' . number_format($need, 2) . ' needed, $' . number_format(max(0, $left), 2) . ' left' . ($per === 'month' ? ' this month' : '') . '). Ask an administrator to increase your budget.'];
  if (ai_total_left() < $need) return [null, 'The site’s monthly AI budget is used up. Ask an administrator to increase it in Settings → AI & Tracking.'];
  $key = s('ai_api_key'); if ($key === '') return [null, 'No API key set (Settings → AI & Tracking).'];
  if (!function_exists('curl_init')) return [null, 'PHP curl extension is missing on the server.'];
  $model = s('ai_model') ?: 'claude-opus-5-5';
  $messages = [['role' => 'user', 'content' => $prompt]];
  $req = ['model' => $model, 'max_tokens' => $maxTokens, 'system' => $system, 'thinking' => ['type' => 'adaptive'], 'output_config' => ['effort' => $effort]];
  $web = (int)$web; $tools = [];
  if (($web & 1) && ai_supports_web($model)) $tools[] = ['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 6];
  if (($web & 2) && ai_supports_web($model)) $tools[] = ['type' => 'web_fetch_20260209', 'name' => 'web_fetch', 'max_uses' => 3, 'max_content_tokens' => 30000];
  if ($tools) $req['tools'] = $tools;
  $headers = ['content-type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01'];
  // Server-side fallback if a safety classifier declines (current Opus / Sonnet 5.5 / Fable models)
  if (preg_match('/^claude-(opus-5|sonnet-5-5|fable-5)/', $model)) { $req['fallbacks'] = 'default'; $headers[] = 'anthropic-beta: server-side-fallback-2026-07-01'; }
  $text = '';
  for ($turn = 0; $turn < 4; $turn++) { // server tools may pause a long turn; resend to let it continue
    $req['messages'] = $messages;
    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($req), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 290, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
    $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
    if ($res === false) return [null, 'Could not reach the AI service: ' . $cerr];
    $j = json_decode($res, true);
    if ($code !== 200) return [null, $j['error']['message'] ?? ('HTTP ' . $code)];
    $stop = $j['stop_reason'] ?? '';
    ai_log($action, $j['model'] ?? $model, $j['usage'] ?? [], $stop !== 'refusal');
    if ($stop === 'refusal') return [null, 'The AI declined this request' . (isset($j['stop_details']['explanation']) ? ': ' . $j['stop_details']['explanation'] : '.')];
    foreach ($j['content'] ?? [] as $blk) if (($blk['type'] ?? '') === 'text') $text .= $blk['text'];
    if ($stop !== 'pause_turn') break;
    $messages[] = ['role' => 'assistant', 'content' => $j['content']];
  }
  if (($stop ?? '') === 'max_tokens' && $text === '') return [null, 'The AI ran out of room — try a shorter article.'];
  return [$text, null];
}
/** Ask for JSON and decode it. */
function ai_json(string $system, string $prompt, int $maxTokens = 16000, string $effort = 'medium', string $action = 'ai', int|bool $web = false): array {
  [$text, $err] = ai_call($system, $prompt, $maxTokens, $effort, $action, $web);
  if ($err) return [null, $err];
  $text = trim(preg_replace('/^```(?:json)?|```$/m', '', trim($text)));
  $a = strpos($text, '{'); $b = strrpos($text, '}');
  $out = ($a !== false && $b !== false) ? json_decode(substr($text, $a, $b - $a + 1), true) : null;
  return is_array($out) ? [$out, null] : [null, 'AI returned an unexpected format. Please try again.'];
}

/* ---------- Rule-based on-page SEO score (free, instant) ---------- */
function seo_check(array $p): array {
  $html = ($p['intro'] ?? '') . ' ' . ($p['content'] ?? '');
  $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
  $words = str_word_count($text);
  $kw = mb_strtolower(trim($p['focus_kw'] ?? ''));
  $title = $p['meta_title'] ?: $p['title']; $full = $title . ' ' . s('seo_title_sep') . ' ' . s('site_name');
  $desc = $p['meta_desc'] ?: $p['excerpt'];
  preg_match_all('#<h2[^>]*>(.*?)</h2>#is', $html, $h2); $h2 = array_map(fn($x) => mb_strtolower(strip_tags($x)), $h2[1]);
  preg_match_all('#<img\b[^>]*>#i', $html, $imgs); $imgs = $imgs[0];
  $noAlt = count(array_filter($imgs, fn($i) => !preg_match('/\balt\s*=\s*"[^"]+"/i', $i)));
  preg_match_all('#<a\b[^>]*href="([^"]+)"#i', $html, $links); $links = $links[1];
  $host = parse_url(SITE_URL, PHP_URL_HOST);
  $internal = count(array_filter($links, fn($u) => str_starts_with($u, '/') || str_contains($u, $host)));
  $sentences = max(1, preg_match_all('/[.!?]+(\s|$)/', $text));
  $avgSent = $words / $sentences;
  $first = mb_strtolower(mb_substr($text, 0, 600));
  $c = []; // [points, max, ok, label, fix]
  $add = function ($max, $ok, $label, $fix, $partial = null) use (&$c) { $c[] = [$ok ? $max : ($partial ?? 0), $max, $ok, $label, $fix]; };
  $add(10, $kw !== '', 'Focus keyword set', 'Add a focus keyword in the SEO box.');
  if ($kw !== '') {
    $add(10, str_contains(mb_strtolower($title), $kw), 'Keyword in SEO title', 'Put the focus keyword near the start of the title.');
    $add(6, str_contains($p['slug'], slugify($kw)), 'Keyword in URL', 'Use the keyword in the URL slug.');
    $add(6, str_contains(mb_strtolower($desc), $kw), 'Keyword in meta description', 'Mention the keyword in the meta description.');
    $add(6, str_contains($first, $kw), 'Keyword in first paragraph', 'Use the keyword in the first 100 words.');
    $add(6, (bool)array_filter($h2, fn($h) => str_contains($h, $kw)), 'Keyword in a H2 heading', 'Use the keyword (or a close variant) in at least one H2.');
  }
  $len = mb_strlen($full);
  $add(8, $len >= 30 && $len <= 65, "SEO title length ($len chars)", 'Keep the full title between 30 and 65 characters.', $len > 0 ? 3 : 0);
  $dl = mb_strlen($desc);
  $add(8, $dl >= 70 && $dl <= 160, "Meta description length ($dl chars)", 'Write a 70–160 character meta description that sells the click.', $dl > 0 ? 3 : 0);
  $add(12, $words >= 900, "Content length ($words words)", 'Most ranking guides are 900+ words — cover the topic more fully.', $words >= 500 ? 6 : 0);
  $add(6, count($h2) >= 3, 'Uses H2 sub-headings (' . count($h2) . ')', 'Split the article into at least 3 H2 sections.');
  $add(6, !empty($p['image']), 'Featured image', 'Add a featured image (it is also used on Google Discover and social).');
  $add(4, !empty($p['image']) ? (bool)($p['image_alt'] ?? '') : false, 'Featured image alt text', 'Describe the featured image in the alt text.');
  $add(4, count($imgs) > 0 && $noAlt === 0, count($imgs) . ' images in content' . ($noAlt ? ", $noAlt without alt" : ''), 'Add 2–4 helpful images inside the article, each with alt text.');
  $add(6, $internal >= 2, "Internal links ($internal)", 'Link to 2+ related articles on your site.', $internal ? 3 : 0);
  $add(4, $avgSent <= 22, 'Readability (avg ' . round($avgSent) . ' words/sentence)', 'Use shorter sentences — aim for under 20 words on average.');
  $add(4, (bool)$p['excerpt'], 'Excerpt written', 'Write a 1–2 sentence excerpt.');
  preg_match_all('#</h2>\s*(<[a-z0-9]+)[^>]*>(.*?)</#is', $html, $af, PREG_SET_ORDER);
  $answerFirst = $af ? count(array_filter($af, fn($m) => strtolower($m[1]) === '<p' && ($w = str_word_count(strip_tags($m[2]))) >= 20 && $w <= 90)) / count($af) : 0;
  $add(4, $answerFirst >= 0.7, 'Answer-first sections for AI search (' . round($answerFirst * 100) . '%)', 'Start each H2 section with a 40–60 word direct answer so Google AI Overviews and ChatGPT can quote it.');
  $got = array_sum(array_column($c, 0)); $max = array_sum(array_column($c, 1));
  return ['score' => (int)round($got / max(1, $max) * 100), 'checks' => $c, 'words' => $words];
}
function score_class(int $s): string { return $s >= 80 ? 'good' : ($s >= 55 ? 'ok' : 'bad'); }

/* ---------- SEO rules shared by the writer and the fixer (keep in sync with seo_check) ---------- */
function is_image_check(string $label): bool { return str_starts_with($label, 'Featured image') || str_contains($label, 'images in content'); }
function text_fails(array $chk): array { return array_values(array_filter($chk['checks'], fn($c) => !$c[2] && !is_image_check($c[3]))); }
function internal_link_list(int $excludeId = 0, int $limit = 40): string {
  $st = db()->prepare("SELECT title, slug FROM posts WHERE status='published' AND type='post' AND id<>? ORDER BY published_at DESC LIMIT $limit"); $st->execute([$excludeId]);
  $rows = $st->fetchAll();
  return $rows ? implode("\n", array_map(fn($r) => "- {$r['title']} → /{$r['slug']}", $rows)) : '(no other articles published yet — skip internal links)';
}
function seo_rules(int $words): string {
  $site = s('site_name'); $sep = s('seo_title_sep'); $max = max(30, 65 - mb_strlen(" $sep $site"));
  return "GOOGLE SEO REQUIREMENTS (every one must pass):\n" .
    "1. meta_title: starts with the focus keyword, 35–{$max} characters (the site appends \" $sep $site\").\n" .
    "2. meta_description: 140–158 characters, contains the focus keyword, ends with a reason to click.\n" .
    "3. The focus keyword appears in the first sentence of the article.\n" .
    "4. At least 6 <h2> headings; the exact focus keyword appears in at least 2 of them.\n" .
    "5. At least " . max(1200, $words) . " words of genuinely useful text (no filler, no repetition).\n" .
    "6. Readability: average sentence length under 18 words; paragraphs of 1–3 sentences.\n" .
    "7. Add 2–4 internal links to the related articles listed below using <a href=\"/slug\">natural anchor text</a> — only these URLs, never invent one.\n" .
    "8. excerpt: 1–2 sentences, 120–200 characters.\n" .
    "8b. Tables: real HTML only — <table><thead><tr><th>…</th></tr></thead><tbody><tr><td>…</td></tr></tbody></table>, 3–5 columns, a header row, no merged cells, no Markdown pipes (|), nothing outside cells.\n" .
    "9. Answer-first for AI search (Google AI Overviews, ChatGPT, Perplexity): the first paragraph under every <h2> is a 40–60 word direct, self-contained answer to that heading, then details follow. Use clear facts, lists and tables that are easy to quote.\n" .
    "10. Helpful content: answer the search intent early, include specifics, steps, pros/cons, a comparison or quick-facts table, an FAQ (4–6 <h3> questions people really ask), and a clear conclusion. Show expertise and honesty; no fake stats, prices or quotes.\n";
}
function ai_fix_post(array $p, array $audit = [], string $extra = ''): array {
  $chk = seo_check($p); $kw = $p['focus_kw'] ?: ($audit['suggested_keyword'] ?? '');
  $fails = array_map(fn($c) => "- {$c[3]}: {$c[4]}", text_fails($chk));
  $issues = array_map(fn($i) => '- [' . ($i['severity'] ?? '') . '] ' . ($i['issue'] ?? '') . ' → ' . ($i['fix'] ?? ''), $audit['issues'] ?? []);
  $missing = $audit['missing_topics'] ?? [];
  $words = max(1200, $chk['words']);
  $prompt = "Improve this existing blog post so it fully satisfies Google's SEO and helpful-content expectations and scores 100 on our checker. Keep the same topic, facts, tone and language, and keep everything that is already good.\n\n" .
    "Title: {$p['title']}\nFocus keyword: " . ($kw ?: '(choose the best one for this article)') . "\nCurrent SEO title: " . ($p['meta_title'] ?: '(none)') . "\nCurrent meta description: " . ($p['meta_desc'] ?: '(none)') . "\nCurrent excerpt: " . ($p['excerpt'] ?: '(none)') .
    "\n\nFailed automatic checks:\n" . ($fails ? implode("\n", $fails) : 'none') .
    "\n\nIssues from the SEO review:\n" . ($issues ? implode("\n", $issues) : 'none') .
    ($missing ? "\n\nMissing topics to add:\n- " . implode("\n- ", $missing) : '') .
    ($extra !== '' ? "\n\nSPECIAL GOAL FOR THIS UPDATE:\n$extra" : '') .
    "\n\n" . seo_rules($words) . "\nRelated articles for internal links:\n" . internal_link_list((int)$p['id']) .
    "\n\nSTRICT RULES:\n- Keep every <img ...> tag exactly as it is, in the same section.\n- Keep every {{aff}}…{{/aff}} and {{cta}} marker exactly as written (you may move them to a better sentence).\n- HTML only: <p>, <h2>, <h3>, <ul>/<ol>/<li>, <strong>, <em>, <a>, <table>/<thead>/<tbody>/<tr>/<th>/<td>, <blockquote>, <img>. No <h1>, no inline styles, no scripts.\n- Don't number headings yourself.\n\nCurrent article HTML:\n" . $p['intro'] . $p['content'] .
    "\n\nReturn ONLY valid JSON: {\"content_html\": \"the full improved article\", \"meta_title\": \"...\", \"meta_description\": \"...\", \"excerpt\": \"...\", \"focus_keyword\": \"...\", \"changes\": [\"short list of what you changed\"]}";
  [$out, $err] = ai_json('You are a senior SEO editor who improves articles without losing their meaning. You follow every requirement and the output format exactly.', $prompt, 24000, 'medium', 'fix');
  if ($err) return [null, $err];
  if (empty($out['content_html']) || mb_strlen(strip_tags($out['content_html'])) < 200) return [null, 'AI returned an incomplete article — nothing was changed.'];
  return [$out, null];
}
/** Save a fixed version: backs up the old one, keeps images/markers, updates slug for drafts. Returns new score. */
function apply_fix(array $p, array $out): int {
  db()->prepare('UPDATE posts SET prev_version=? WHERE id=?')->execute([json_encode(['intro' => $p['intro'], 'content' => $p['content'], 'meta_title' => $p['meta_title'], 'meta_desc' => $p['meta_desc'], 'excerpt' => $p['excerpt'], 'focus_kw' => $p['focus_kw'], 'at' => now()], JSON_UNESCAPED_UNICODE), $p['id']]);
  $kw = trim($out['focus_keyword'] ?? '') ?: $p['focus_kw'];
  $slug = $p['slug'];
  if ($kw !== '' && !str_contains($slug, slugify($kw)) && $p['status'] !== 'published') {
    $new = slugify($kw); $c = db()->prepare('SELECT COUNT(*) FROM posts WHERE slug=? AND id<>?'); $c->execute([$new, $p['id']]); if (!$c->fetchColumn()) $slug = $new;
  }
  db()->prepare('UPDATE posts SET intro=?, content=?, meta_title=?, meta_desc=?, excerpt=?, focus_kw=?, slug=?, updated_at=? WHERE id=?')->execute(['', md_tables_to_html($out['content_html']),
    mb_substr(trim($out['meta_title'] ?? $p['meta_title']), 0, 70), mb_substr(trim($out['meta_description'] ?? $p['meta_desc']), 0, 170), mb_substr(trim($out['excerpt'] ?? $p['excerpt']), 0, 300), $kw, $slug, now(), $p['id']]);
  $st = db()->prepare('SELECT * FROM posts WHERE id=?'); $st->execute([$p['id']]);
  return seo_check($st->fetch())['score'];
}
