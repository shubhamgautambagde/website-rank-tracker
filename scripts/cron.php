<?php
declare(strict_types=1);
// CLI cron: php scripts/cron.php  (suggested once daily, e.g. 06:00 server time)
// Processes due scheduled rank checks. No SERP/rank API is connected in this
// build, so due checks become 'blocked_not_connected' — nothing is fetched,
// scraped or invented — and recurring checks re-queue their next date.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
require dirname(__DIR__) . '/app/lib.php';
$result = run_cron(db());
echo 'blocked_not_connected=' . $result['blocked_not_connected']
   . ' requeued=' . $result['requeued'] . PHP_EOL;
