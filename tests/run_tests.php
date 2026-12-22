<?php
declare(strict_types=1);
/* Unit + integration tests: php tests/run_tests.php
   Uses an in-memory SQLite DB with the demo schema/seed. No network, no
   live SERP data — sample ranks only, exactly as labelled in the app. */
require dirname(__DIR__) . '/app/lib.php';

$pass = 0; $fail = 0;
function ok(bool $cond, string $name): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "PASS  $name\n"; }
    else { $fail++; echo "FAIL  $name\n"; }
}
function approx(float $a, float $b, float $eps = 0.15): bool { return abs($a - $b) <= $eps; }

/* --- Position parsing: not-found is separate from zero --- */
ok(parse_position_input('7') === ['ok'=>true,'position'=>7], 'parse position 7');
ok(parse_position_input('') === ['ok'=>true,'position'=>null], 'blank position = not found (null)');
ok(parse_position_input('NF') === ['ok'=>true,'position'=>null], 'NF = not found');
ok(parse_position_input('not found')['position'] === null, '"not found" = null');
ok(parse_position_input('>100')['position'] === null, '>100 = not found');
ok(parse_position_input('0')['ok'] === false, 'position 0 is rejected (never stored)');
ok(parse_position_input('101')['ok'] === false, 'position 101 rejected');
ok(parse_position_input('abc')['ok'] === false, 'non-numeric position rejected');
ok(parse_position_input('-3')['ok'] === false, 'negative position rejected');
ok(valid_position(1) && valid_position(100) && !valid_position(0) && !valid_position(101), 'valid_position bounds 1..100');

/* --- Dates --- */
ok(valid_date_str('2026-02-28') && !valid_date_str('2026-02-30') && !valid_date_str('28-02-2026'), 'date validation incl. impossible dates');

/* --- Domain matching (target domain correctness) --- */
ok(normalize_domain('https://www.Example.com/path?x=1') === 'example.com', 'normalize domain strips scheme/www/path');
ok(normalize_domain('example.com') === 'example.com', 'normalize bare domain');
ok(normalize_domain('not a domain') === '', 'invalid domain rejected');
ok(domain_matches('https://www.example.com/shoes', 'example.com'), 'www URL matches domain');
ok(domain_matches('https://blog.example.com/post', 'example.com'), 'subdomain matches domain');
ok(!domain_matches('https://evil-example.com/', 'example.com'), 'lookalike evil-example.com does NOT match');
ok(!domain_matches('https://example.com.evil.com/', 'example.com'), 'example.com.evil.com does NOT match');
ok(!domain_matches('https://other.com/example.com', 'example.com'), 'domain in path does NOT match');

/* --- Change math + labels --- */
ok(position_change(12, 7) === 5, 'improvement 12->7 is +5');
ok(position_change(7, 12) === -5, 'drop 7->12 is -5');
ok(position_change(null, 7) === null && position_change(7, null) === null, 'change is null when either side not found');
ok(change_label(null, 9, true) === 'entered at #9', 'entered label');
ok(change_label(9, null, true) === 'dropped out (was #9)', 'dropped out label');
ok(change_label(null, null, true) === 'still not found', 'still not found label');
ok(change_label(5, 5, true) === '— 0', 'unchanged label');
ok(position_label(null) === 'Not found' && position_label(null,false) === 'no data' && position_label(3) === '#3',
   'position labels keep not-found vs no-data separate');

/* --- Visibility + buckets + average --- */
ok(approx(visibility_points(1), 100.0), 'visibility points #1 = 100');
ok(approx(visibility_points(10), 15.8), 'visibility points #10 ≈ 15.8');
ok(visibility_points(null) === 0.0, 'not found scores 0 points');
ok(approx(visibility_score([1, null]), 50.0), 'visibility averages incl. not-found zeros');
ok(visibility_score([]) === 0.0, 'visibility of empty set is 0');
$b = bucket_counts([2, 5, 40, null, 100], 1);
ok($b === ['top3'=>1,'top10'=>2,'top100'=>4,'not_found'=>1,'no_data'=>1,'total'=>6],
   'buckets cumulative; not_found and no_data separate');
ok(average_position([4, 6, null]) === 5.0, 'average position ignores not-found');
ok(average_position([null]) === null, 'average position null when none found');

/* --- Movement alert kinds --- */
ok(movement_kind(20, 14, true, 5) === 'gain', 'gain beyond threshold alerts');
ok(movement_kind(14, 20, true, 5) === 'drop', 'drop beyond threshold alerts');
ok(movement_kind(20, 17, true, 5) === null, 'move inside threshold does not alert');
ok(movement_kind(null, 40, true, 5) === 'gain', 'entering results alerts as gain');
ok(movement_kind(40, null, true, 5) === 'drop', 'dropping out alerts as drop');
ok(movement_kind(20, 10, true, 5, 'drop') === null, 'direction filter suppresses gains');
ok(movement_kind(null, 5, false, 5) === null, 'first record never alerts');

/* --- Schedule math --- */
ok(next_schedule_date('2026-01-01','weekly','2026-01-01') === '2026-01-08', 'weekly next date');
ok(next_schedule_date('2026-01-01','daily','2026-01-05') === '2026-01-06', 'daily next date advances past today');
ok(next_schedule_date('2026-01-01','manual','2026-01-01') === null, 'manual checks do not recur');

/* --- SVG chart from stored-style data --- */
$svg = svg_line_chart([['label'=>'2026-01-01','value'=>10.0],['label'=>'2026-01-08','value'=>null],
                       ['label'=>'2026-01-15','value'=>6.0],['label'=>'2026-01-22','value'=>4.0]], true);
ok(str_contains($svg, '<svg') && str_contains($svg, '<polyline'), 'SVG chart renders polyline');
ok(substr_count($svg, '<circle') === 3, 'SVG chart skips null (not-found) points, breaking the line');
ok(str_contains(svg_line_chart([], false), 'No chart data'), 'empty chart has honest empty state');

/* --- CSV parsing --- */
$csv = "keyword,checked_on,position,url_found,device,location\n"
     . "buy shoes,2026-01-10,6,https://example.com/shoes,desktop,\"Mumbai, India\"\n"
     . "best shoes,2026-01-10,NF,,mobile,\"Mumbai, India\"\n"
     . "bad zero,2026-01-10,0,,desktop,\n"
     . "bad date,2026-13-40,5,,desktop,\n";
$parsed = parse_rank_csv($csv);
ok(count($parsed['rows']) === 2 && count($parsed['errors']) === 2, 'CSV parse keeps good rows, reports bad rows');
ok($parsed['rows'][1]['position'] === null, 'CSV NF imports as null, not 0');
ok(str_contains(implode(' ', $parsed['errors']), 'Line 4'), 'CSV errors carry line numbers');
ok(parse_rank_csv("keyword,position\nx,5\n")['errors'] !== [], 'CSV missing checked_on column is an error');
ok(str_contains(rows_to_csv(['a','b'], [['x,y','NF']]), '"x,y",NF'), 'CSV export quotes commas');

/* --- DB integration on seeded demo (sample data) --- */
$pdo = new PDO('sqlite::memory:', null, null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('PRAGMA foreign_keys = ON');
create_schema_sqlite($pdo);
seed_demo($pdo);

$user = fetch_one($pdo, "SELECT * FROM users WHERE email='user@example.com'");
$other = fetch_one($pdo, "SELECT * FROM users WHERE email='other@example.com'");
$admin = fetch_one($pdo, "SELECT * FROM users WHERE email='admin@example.com'");
ok($user && password_verify('User@12345', $user['password_hash']), 'seeded demo user login verifies');

$projects = fetch_all($pdo, 'SELECT * FROM projects WHERE user_id=? ORDER BY id', [(int)$user['id']]);
ok(count($projects) === 2, 'demo user owns 2 sample projects');
$project = $projects[0];
ok(can_access_project($user, $project) && !can_access_project($other, $project)
   && can_access_project($admin, $project), 'ownership: owner+admin allowed, other user denied (IDOR guard)');

$rows = keywords_with_latest($pdo, $user, (int)$project['id']);
ok(count($rows) === 6, 'sample project has 6 tracked keywords');
$byKw = []; foreach ($rows as $r) $byKw[$r['keyword']] = $r;
ok($byKw['buy running shoes online']['latest_position'] === 6
   && $byKw['buy running shoes online']['prev_position'] === 8, 'latest/previous positions resolved correctly');
ok($byKw['buy running shoes online']['latest_source'] === 'sample', 'sample history labelled source=sample');
$s = summarise_keywords($rows);
ok($s['buckets']['top3'] === 1 && $s['buckets']['top10'] === 2 && $s['buckets']['not_found'] === 0,
   'seeded buckets: 1 in top3, 2 in top10, 0 not found');
ok($s['visibility'] > 0 && $s['avg_position'] !== null, 'seeded visibility/average computed');

$alerts = movement_alerts($pdo, $user, (int)$project['id']);
ok(count($alerts) === 1 && $alerts[0]['keyword'] === 'shoe size guide' && $alerts[0]['alert_kind'] === 'drop',
   'alerts: only the ±5+ drop (27->34) alerts at threshold 5');
$trend = visibility_trend($pdo, (int)$project['id']);
ok(count($trend) === 8 && $trend[7]['value'] > $trend[0]['value'], 'visibility trend has 8 weekly points, improving overall');

/* Manual record write path + guards */
$kid = (int)$byKw['trail shoes india']['id'];
$today = today_str();
ok(upsert_rank_record($pdo,$kid,$today,1,'https://www.example-store.test/trail-shoes','manual','test',(int)$user['id']) === 'updated',
   'same-day record upserts instead of duplicating');
try { upsert_rank_record($pdo,$kid,'2999-01-01',5,'','manual','',(int)$user['id']); ok(false,'future check date rejected'); }
catch (RankException) { ok(true,'future check date rejected'); }
try { upsert_rank_record($pdo,$kid,$today,0,'','manual','',(int)$user['id']); ok(false,'position 0 write rejected'); }
catch (RankException) { ok(true,'position 0 write rejected'); }

/* CSV import into DB: update, create-missing, ambiguity, mismatch warning */
$importCsv = "keyword,checked_on,position,url_found,device,location\n"
    . "buy running shoes online,$today,5,https://www.example-store.test/running-shoes,desktop,\"Mumbai, India\"\n"
    . "brand new keyword,$today,NF,,desktop,\"Mumbai, India\"\n"
    . "trail shoes india,$today,2,https://wrong-domain.example.net/x,desktop,\"Pune, India\"\n";
$p2 = parse_rank_csv($importCsv);
$rep = import_rank_rows($pdo, $project, $p2['rows'], false, (int)$user['id']);
ok($rep['updated'] === 2 && count($rep['errors']) === 1, 'import without create-missing reports unknown keyword');
ok(count($rep['warnings']) === 1 && str_contains($rep['warnings'][0],'does not match project domain'),
   'import warns on URL/domain mismatch but still imports');
$rep2 = import_rank_rows($pdo, $project, $p2['rows'], true, (int)$user['id']);
ok($rep2['created_keywords'] === 1, 'import with create-missing adds the keyword');
$nf = fetch_one($pdo, "SELECT r.position FROM rank_records r JOIN tracked_keywords k ON k.id=r.keyword_id
                       WHERE k.keyword='brand new keyword'");
ok($nf !== null && $nf['position'] === null, 'imported NF stored as NULL position');

/* Scheduled queue: honestly blocked, recurring re-queues, duplicates skipped */
$before = (int)$pdo->query("SELECT COUNT(*) FROM check_queue WHERE status='queued'")->fetchColumn();
$result = process_queue($pdo, today_str());
ok($result['blocked_not_connected'] === 0, 'future queued checks are not processed early');
$yesterday = (new DateTimeImmutable(today_str()))->modify('-1 day')->format('Y-m-d');
$pdo->prepare("UPDATE check_queue SET status='queued' WHERE scheduled_for=?")->execute([$yesterday]);
$result = process_queue($pdo, today_str());
ok($result['blocked_not_connected'] === 6, 'due checks become blocked_not_connected (no SERP API, nothing invented)');
$blockedDetail = fetch_one($pdo, "SELECT detail FROM check_queue WHERE status='blocked_not_connected' LIMIT 1");
ok(str_contains($blockedDetail['detail'], 'NOT run'), 'blocked detail honestly says check was NOT run');
ok((int)$pdo->query("SELECT COUNT(*) FROM check_queue WHERE status='queued'")->fetchColumn() >= $before,
   'recurring weekly checks remain queued for their next date');
$n1 = enqueue_project_checks($pdo, $project, today_str(), 'weekly');
$n2 = enqueue_project_checks($pdo, $project, today_str(), 'weekly');
ok($n2 === 0, 'enqueue skips same-day duplicates');

/* Competitor seed + rate limit */
$comp = fetch_one($pdo, 'SELECT * FROM competitors WHERE project_id=?', [(int)$project['id']]);
ok($comp !== null && (int)$pdo->query('SELECT COUNT(*) FROM competitor_ranks')->fetchColumn() === 8,
   'sample competitor with 8 sample comparison ranks seeded');
ok(rate_limit_ok($pdo,'login','203.0.113.9',2) && rate_limit_ok($pdo,'login','203.0.113.9',2)
   && !rate_limit_ok($pdo,'login','203.0.113.9',2), 'login rate limit blocks after allowance');
ok(serp_configured() === false, 'no SERP provider configured in this build (honest not-connected state)');

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
