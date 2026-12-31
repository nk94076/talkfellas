<?php
// SEO Autopilot — run from the server's cron, never from a browser:
//   php /home/talkfellas/htdocs/talkfellas.com/inc/cron-agent.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require __DIR__ . '/helpers.php';
require __DIR__ . '/ai.php';
require __DIR__ . '/agents.php';
agents_schema();
require __DIR__ . '/writer.php';
require __DIR__ . '/autopilot.php';
if (s('agent_on') !== '1' && !in_array('--force', $argv, true)) { echo "Autopilot is off (Admin → Autopilot → Settings).\n"; exit(0); }
[$ok, $msg] = agent_run('cron');
echo date('Y-m-d H:i') . ' ' . $msg . "\n";
