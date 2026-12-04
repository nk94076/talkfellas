<?php
/* ---------- Claude API (raw HTTP, same as the rest of this PHP app) ---------- */
// USD per 1M tokens [input, output] — list prices; edit if Anthropic changes them
function ai_prices(): array { return ['claude-opus-5-5' => [4, 20], 'claude-sonnet-5-5' => [2, 10], 'claude-haiku-5-5' => [0.10, 0.50], 'claude-fable-5-2' => [8, 40], 'claude-opus-5' => [5, 25], 'claude-sonnet-5' => [2, 10]]; }
function ai_log(string $action, string $model, array $u, bool $ok): void {
  [$pi, $po] = ai_prices()[$model] ?? [4, 20];
  $in = (int)($u['input_tokens'] ?? 0); $out = (int)($u['output_tokens'] ?? 0);
  $cw = (int)($u['cache_creation_input_tokens'] ?? 0); $cr = (int)($u['cache_read_input_tokens'] ?? 0);
  $cost = ($in * $pi + $cw * $pi * 1.25 + $cr * $pi * 0.1 + $out * $po) / 1e6;
  db()->prepare('INSERT INTO ai_usage (user_id, action, model, input_tokens, output_tokens, cache_tokens, cost, ok, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute([(int)($_SESSION['uid'] ?? 0), $action, $model, $in + $cw + $cr, $out, $cw + $cr, $cost, (int)$ok, now()]);
  $GLOBALS['AI_LAST_USAGE_ID'] = (int)db()->lastInsertId();
}
function ai_call(string $system, string $prompt, int $maxTokens = 16000, string $effort = 'medium', string $action = 'ai'): array {
  $key = s('ai_api_key'); if ($key === '') return [null, 'No API key set (Settings → AI & Tracking).'];
  if (!function_exists('curl_init')) return [null, 'PHP curl extension is missing on the server.'];
  $model = s('ai_model') ?: 'claude-opus-5-5';
  $req = ['model' => $model, 'max_tokens' => $maxTokens, 'system' => $system,
    'thinking' => ['type' => 'adaptive'], 'output_config' => ['effort' => $effort],
    'messages' => [['role' => 'user', 'content' => $prompt]]];
  $headers = ['content-type: application/json', 'x-api-key: ' . $key, 'anthropic-version: 2023-06-01'];
  // Server-side fallback if a safety classifier declines (supported on the current Opus / Sonnet / Fable models)
  if (preg_match('/^claude-(opus-5|sonnet-5-5|fable-5)/', $model)) { $req['fallbacks'] = 'default'; $headers[] = 'anthropic-beta: server-side-fallback-2026-07-01'; }
  $ch = curl_init('https://api.anthropic.com/v1/messages');
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($req), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 290, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
  $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
  if ($res === false) return [null, 'Could not reach the AI service: ' . $cerr];
  $j = json_decode($res, true);
  if ($code !== 200) return [null, $j['error']['message'] ?? ('HTTP ' . $code)];
  $stop = $j['stop_reason'] ?? '';
  ai_log($action, $j['model'] ?? $model, $j['usage'] ?? [], $stop !== 'refusal');
  if ($stop === 'refusal') return [null, 'The AI declined this request' . (isset($j['stop_details']['explanation']) ? ': ' . $j['stop_details']['explanation'] : '.')];
  $text = ''; foreach ($j['content'] ?? [] as $b) if (($b['type'] ?? '') === 'text') $text .= $b['text'];
  if ($stop === 'max_tokens' && $text === '') return [null, 'The AI ran out of room — try a shorter article.'];
  return [$text, null];
}
/** Ask for JSON and decode it. */
function ai_json(string $system, string $prompt, int $maxTokens = 16000, string $effort = 'medium', string $action = 'ai'): array {
  [$text, $err] = ai_call($system, $prompt, $maxTokens, $effort, $action);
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
  $got = array_sum(array_column($c, 0)); $max = array_sum(array_column($c, 1));
  return ['score' => (int)round($got / max(1, $max) * 100), 'checks' => $c, 'words' => $words];
}
function score_class(int $s): string { return $s >= 80 ? 'good' : ($s >= 55 ? 'ok' : 'bad'); }
