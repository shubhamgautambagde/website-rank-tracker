<?php
declare(strict_types=1);

/* Website Rank Tracker — core library.
   Production: MySQL 8 via config.php (see config.example.php / installer).
   No config.php: labelled SQLite DEMO with fictional sample rank history.
   IMPORTANT HONESTY RULE: this build has NO SERP/rank API connected
   (no SerpApi/DataForSEO/Google adapter). Ranks enter the system only by
   manual entry or CSV import by the user, or as clearly-labelled sample
   seed data. Nothing here scrapes a search engine or invents a live rank.
   A "not found" result is stored as position = NULL — never as 0. */

function app_root(): string { return dirname(__DIR__); }
function e($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
function now_utc(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('UTC')); }
function fmt_utc(DateTimeImmutable $d): string { return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
function today_str(): string { return now_utc()->format('Y-m-d'); }
function valid_tz(string $tz): bool { return in_array($tz, timezone_identifiers_list(), true); }

function load_config(): ?array {
    $f = app_root() . '/config.php';
    if (is_file($f)) { $c = require $f; if (is_array($c)) return $c; }
    return null;
}
function is_demo(): bool { return load_config() === null; }

/* A SERP provider counts as "configured" only if config.php carries both a
   provider name and a key — and even then this build ships no provider
   adapter, so queued checks still cannot run (see process_queue()). */
function serp_configured(): bool {
    $c = load_config();
    return $c !== null && !empty($c['serp_provider']) && !empty($c['serp_api_key']);
}

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $cfg = load_config();
    if ($cfg && ($cfg['driver'] ?? '') === 'mysql') {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $cfg['host'], (int)($cfg['port'] ?? 3306), $cfg['database']);
        $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }
    // Labelled SQLite DEMO fallback (no config.php present).
    $path = getenv('APP_DB_PATH') ?: (app_root() . '/storage/demo.sqlite');
    $fresh = !is_file($path);
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    if ($fresh) { create_schema_sqlite($pdo); seed_demo($pdo); }
    return $pdo;
}

function create_schema_sqlite(PDO $pdo): void {
    $sql = [
    "CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'user', is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS projects (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL, domain TEXT NOT NULL, default_location TEXT DEFAULT '', default_language TEXT NOT NULL DEFAULT 'en', default_country TEXT NOT NULL DEFAULT 'IN', timezone TEXT NOT NULL DEFAULT 'Asia/Kolkata', check_frequency TEXT NOT NULL DEFAULT 'weekly', is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS tracked_keywords (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, keyword TEXT NOT NULL, device TEXT NOT NULL DEFAULT 'desktop', location TEXT DEFAULT '', country_code TEXT NOT NULL DEFAULT 'IN', language_code TEXT NOT NULL DEFAULT 'en', search_engine TEXT NOT NULL DEFAULT 'google', target_url TEXT DEFAULT '', tags TEXT DEFAULT '', is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, UNIQUE(project_id, keyword, device, location, language_code, search_engine))",
    "CREATE TABLE IF NOT EXISTS rank_records (id INTEGER PRIMARY KEY AUTOINCREMENT, keyword_id INTEGER NOT NULL, checked_on TEXT NOT NULL, position INTEGER NULL, url_found TEXT DEFAULT '', source TEXT NOT NULL DEFAULT 'manual', notes TEXT DEFAULT '', created_by INTEGER, created_at TEXT NOT NULL, UNIQUE(keyword_id, checked_on))",
    "CREATE INDEX IF NOT EXISTS idx_rank_kw_date ON rank_records(keyword_id, checked_on)",
    "CREATE TABLE IF NOT EXISTS competitors (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, name TEXT NOT NULL, domain TEXT NOT NULL, created_at TEXT NOT NULL, UNIQUE(project_id, domain))",
    "CREATE TABLE IF NOT EXISTS competitor_ranks (id INTEGER PRIMARY KEY AUTOINCREMENT, competitor_id INTEGER NOT NULL, keyword_id INTEGER NOT NULL, checked_on TEXT NOT NULL, position INTEGER NULL, url_found TEXT DEFAULT '', source TEXT NOT NULL DEFAULT 'manual', created_at TEXT NOT NULL, UNIQUE(competitor_id, keyword_id, checked_on))",
    "CREATE TABLE IF NOT EXISTS alert_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, project_id INTEGER NULL, threshold INTEGER NOT NULL DEFAULT 5, direction TEXT NOT NULL DEFAULT 'both', is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL, UNIQUE(user_id, project_id))",
    "CREATE TABLE IF NOT EXISTS check_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, keyword_id INTEGER NOT NULL, user_id INTEGER NOT NULL, scheduled_for TEXT NOT NULL, frequency TEXT NOT NULL DEFAULT 'weekly', status TEXT NOT NULL DEFAULT 'queued', detail TEXT DEFAULT '', created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(keyword_id, scheduled_for))",
    "CREATE INDEX IF NOT EXISTS idx_queue_status ON check_queue(status, scheduled_for)",
    "CREATE TABLE IF NOT EXISTS audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, actor TEXT DEFAULT '', action TEXT NOT NULL, detail TEXT DEFAULT '', created_at TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS rate_limits (id INTEGER PRIMARY KEY AUTOINCREMENT, bucket TEXT NOT NULL, ip_hash TEXT NOT NULL, created_at TEXT NOT NULL)",
    "CREATE INDEX IF NOT EXISTS idx_rate ON rate_limits(bucket, ip_hash, created_at)",
    ];
    foreach ($sql as $s) $pdo->exec($s);
}

function fetch_one(PDO $pdo, string $sql, array $p = []): ?array {
    $st = $pdo->prepare($sql); $st->execute($p); $r = $st->fetch(); return $r ?: null;
}
function fetch_all(PDO $pdo, string $sql, array $p = []): array {
    $st = $pdo->prepare($sql); $st->execute($p); return $st->fetchAll();
}
function setting(PDO $pdo, string $k, string $default = ''): string {
    $st = $pdo->prepare('SELECT v FROM settings WHERE k = ?'); $st->execute([$k]);
    $v = $st->fetchColumn(); return $v === false ? $default : (string)$v;
}
function set_setting(PDO $pdo, string $k, string $v): void {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $pdo->prepare('INSERT INTO settings (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)')->execute([$k,$v]);
    } else {
        $pdo->prepare('INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k,$v]);
    }
}
function audit(PDO $pdo, string $actor, string $action, string $detail=''): void {
    $pdo->prepare('INSERT INTO audit_logs (actor,action,detail,created_at) VALUES (?,?,?,?)')
        ->execute([$actor,$action,substr($detail,0,500),fmt_utc(now_utc())]);
}
function rate_limit_ok(PDO $pdo, string $bucket, string $ip, int $maxPerHour): bool {
    $hash = hash('sha256', $ip);
    $since = fmt_utc(now_utc()->modify('-1 hour'));
    $c = fetch_one($pdo,'SELECT COUNT(*) AS c FROM rate_limits WHERE bucket=? AND ip_hash=? AND created_at>?',[$bucket,$hash,$since]);
    if ((int)$c['c'] >= $maxPerHour) return false;
    $pdo->prepare('INSERT INTO rate_limits (bucket,ip_hash,created_at) VALUES (?,?,?)')->execute([$bucket,$hash,fmt_utc(now_utc())]);
    return true;
}

/* ---------------- Pure rank math (unit-tested) ---------------- */

/** Normalise user-typed domain/URL to a bare lowercase host, or '' if invalid. */
function normalize_domain(string $in): string {
    $s = trim(strtolower($in));
    if ($s === '') return '';
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#', $s)) $s = 'https://' . $s;
    $host = parse_url($s, PHP_URL_HOST);
    if (!is_string($host) || $host === '') return '';
    $host = rtrim($host, '.');
    if (str_starts_with($host, 'www.')) $host = substr($host, 4);
    if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $host)) return '';
    return $host;
}

/** Does $url belong to $domain (exact host or a subdomain of it)?
    Lookalikes such as evil-example.com or example.com.evil.com do NOT match. */
function domain_matches(string $url, string $domain): bool {
    $d = normalize_domain($domain);
    if ($d === '') return false;
    $s = trim($url);
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $s)) $s = 'https://' . $s;
    $host = parse_url($s, PHP_URL_HOST);
    if (!is_string($host) || $host === '') return false;
    $host = rtrim(strtolower($host), '.');
    if (str_starts_with($host, 'www.')) $host = substr($host, 4);
    return $host === $d || str_ends_with($host, '.' . $d);
}

function valid_position($p): bool {
    return is_int($p) && $p >= 1 && $p <= 100;
}

/** Parse a position typed/imported by a user.
    Returns ['ok'=>true,'position'=>?int] — null means "not found" (blank,
    NF, "not found", "-" or ">100"). Position 0 is rejected: not-found is
    represented separately from zero, per the brief. */
function parse_position_input(string $in): array {
    $s = trim(strtolower($in));
    if (in_array($s, ['', 'nf', 'not found', 'notfound', '-', '—', '>100', '100+', 'none', 'null'], true))
        return ['ok'=>true, 'position'=>null];
    if (!preg_match('/^\d+$/', $s)) return ['ok'=>false, 'position'=>null];
    $n = (int)$s;
    if (!valid_position($n)) return ['ok'=>false, 'position'=>null];
    return ['ok'=>true, 'position'=>$n];
}

function valid_date_str(string $s): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return false;
    [$y,$m,$d] = array_map('intval', explode('-', $s));
    return checkdate($m, $d, $y);
}

/** Change from previous to current position. Positive = improved (moved up).
    Null when either side is not-found / missing — use change_label() then. */
function position_change(?int $prev, ?int $curr): ?int {
    if ($prev === null || $curr === null) return null;
    return $prev - $curr;
}

function change_label(?int $prev, ?int $curr, bool $hasPrev): string {
    if (!$hasPrev) return 'first record';
    if ($prev === null && $curr === null) return 'still not found';
    if ($prev === null) return 'entered at #' . $curr;
    if ($curr === null) return 'dropped out (was #' . $prev . ')';
    $c = $prev - $curr;
    if ($c > 0) return '▲ ' . $c;
    if ($c < 0) return '▼ ' . abs($c);
    return '— 0';
}

function position_label(?int $p, bool $hasRecord = true): string {
    if (!$hasRecord) return 'no data';
    return $p === null ? 'Not found' : '#' . $p;
}

/** Internal visibility points for one position (NOT a Google metric):
    100 × position^-0.8, so #1=100, #2≈57, #3≈42, #10≈16, #100≈2.5.
    Not-found / no data = 0 points. */
function visibility_points(?int $p): float {
    if ($p === null || !valid_position($p)) return 0.0;
    return 100.0 * pow($p, -0.8);
}

/** Visibility score 0–100: average points across the given latest positions.
    $positions may contain null (not found). Empty list => 0. */
function visibility_score(array $positions): float {
    if (!$positions) return 0.0;
    $sum = 0.0;
    foreach ($positions as $p) $sum += visibility_points($p === null ? null : (int)$p);
    return round($sum / count($positions), 1);
}

/** Bucket counts over latest positions. top10/top100 are cumulative
    (they include the better buckets); not_found and no_data stay separate. */
function bucket_counts(array $positions, int $noData = 0): array {
    $b = ['top3'=>0,'top10'=>0,'top100'=>0,'not_found'=>0,'no_data'=>$noData,'total'=>count($positions)+$noData];
    foreach ($positions as $p) {
        if ($p === null) { $b['not_found']++; continue; }
        $p = (int)$p;
        if ($p <= 3) $b['top3']++;
        if ($p <= 10) $b['top10']++;
        if ($p <= 100) $b['top100']++;
    }
    return $b;
}

function average_position(array $positions): ?float {
    $found = array_filter($positions, fn($p) => $p !== null);
    if (!$found) return null;
    return round(array_sum(array_map('intval', $found)) / count($found), 1);
}

/** Is the move between the last two records alert-worthy?
    Returns 'gain'|'drop'|null. Entering the results counts as a gain and
    dropping out as a drop, regardless of threshold. */
function movement_kind(?int $prev, ?int $curr, bool $hasPrev, int $threshold, string $direction = 'both'): ?string {
    if (!$hasPrev) return null;
    $kind = null;
    if ($prev === null && $curr !== null) $kind = 'gain';
    elseif ($prev !== null && $curr === null) $kind = 'drop';
    elseif ($prev !== null && $curr !== null) {
        $c = $prev - $curr;
        if ($c >= max(1,$threshold)) $kind = 'gain';
        elseif ($c <= -max(1,$threshold)) $kind = 'drop';
    }
    if ($kind === null) return null;
    if ($direction === 'gain' && $kind !== 'gain') return null;
    if ($direction === 'drop' && $kind !== 'drop') return null;
    return $kind;
}

/** Next scheduled date for a recurring check, advanced until it is after $today. */
function next_schedule_date(string $scheduledFor, string $frequency, string $today): ?string {
    if (!in_array($frequency, ['daily','weekly'], true)) return null;
    $step = $frequency === 'daily' ? '+1 day' : '+7 days';
    $d = new DateTimeImmutable($scheduledFor, new DateTimeZone('UTC'));
    $t = new DateTimeImmutable($today, new DateTimeZone('UTC'));
    do { $d = $d->modify($step); } while ($d <= $t);
    return $d->format('Y-m-d');
}

/* ---------------- Ownership / queries ---------------- */

function can_access_project(?array $user, ?array $project): bool {
    if (!$user || !$project) return false;
    return $user['role'] === 'admin' || (int)$project['user_id'] === (int)$user['id'];
}
function get_project(PDO $pdo, int $id): ?array {
    return fetch_one($pdo, 'SELECT * FROM projects WHERE id=?', [$id]);
}
function get_keyword(PDO $pdo, int $id): ?array {
    return fetch_one($pdo,
        'SELECT k.*, p.user_id AS owner_id, p.name AS project_name, p.domain AS project_domain
         FROM tracked_keywords k JOIN projects p ON p.id=k.project_id WHERE k.id=?', [$id]);
}

/** Keywords with latest + previous record (position/date), scoped to owner
    (admin sees all). $projectId 0 = all of the user's projects. */
function keywords_with_latest(PDO $pdo, array $user, int $projectId = 0): array {
    $sql = "SELECT k.*, p.name AS project_name, p.domain AS project_domain, p.user_id AS owner_id,
        (SELECT position FROM rank_records WHERE keyword_id=k.id ORDER BY checked_on DESC, id DESC LIMIT 1) AS latest_position,
        (SELECT checked_on FROM rank_records WHERE keyword_id=k.id ORDER BY checked_on DESC, id DESC LIMIT 1) AS latest_on,
        (SELECT url_found FROM rank_records WHERE keyword_id=k.id ORDER BY checked_on DESC, id DESC LIMIT 1) AS latest_url,
        (SELECT source FROM rank_records WHERE keyword_id=k.id ORDER BY checked_on DESC, id DESC LIMIT 1) AS latest_source,
        (SELECT position FROM rank_records WHERE keyword_id=k.id ORDER BY checked_on DESC, id DESC LIMIT 1 OFFSET 1) AS prev_position,
        (SELECT checked_on FROM rank_records WHERE keyword_id=k.id ORDER BY checked_on DESC, id DESC LIMIT 1 OFFSET 1) AS prev_on,
        (SELECT COUNT(*) FROM rank_records WHERE keyword_id=k.id) AS record_count
        FROM tracked_keywords k JOIN projects p ON p.id=k.project_id WHERE 1=1";
    $params = [];
    if ($user['role'] !== 'admin') { $sql .= ' AND p.user_id=?'; $params[] = (int)$user['id']; }
    if ($projectId > 0) { $sql .= ' AND k.project_id=?'; $params[] = $projectId; }
    $sql .= ' ORDER BY p.name, k.keyword, k.device';
    $rows = fetch_all($pdo, $sql, $params);
    foreach ($rows as &$r) {
        foreach (['latest_position','prev_position'] as $f)
            $r[$f] = $r[$f] === null ? null : (int)$r[$f];
        $r['has_record'] = (int)$r['record_count'] > 0;
        $r['has_prev'] = (int)$r['record_count'] > 1;
    }
    unset($r);
    return $rows;
}

/** Summary stats from keywords_with_latest() rows. */
function summarise_keywords(array $rows): array {
    $positions = []; $noData = 0; $gains = 0; $drops = 0;
    foreach ($rows as $r) {
        if (!$r['has_record']) { $noData++; continue; }
        $positions[] = $r['latest_position'];
        $c = position_change($r['prev_position'], $r['latest_position']);
        if ($c !== null && $c > 0) $gains++;
        if ($c !== null && $c < 0) $drops++;
    }
    return [
        'keywords' => count($rows),
        'visibility' => visibility_score($positions),
        'avg_position' => average_position($positions),
        'buckets' => bucket_counts($positions, $noData),
        'gains' => $gains, 'drops' => $drops,
    ];
}

/** Movement alerts across the user's keywords, using their alert rule
    (project-specific rule wins over the all-projects rule; default ±5). */
function movement_alerts(PDO $pdo, array $user, int $projectId = 0): array {
    $rules = fetch_all($pdo, 'SELECT * FROM alert_rules WHERE user_id=? AND is_active=1', [(int)$user['id']]);
    $byProject = []; $global = null;
    foreach ($rules as $r) {
        if ($r['project_id'] === null) $global = $r; else $byProject[(int)$r['project_id']] = $r;
    }
    $alerts = [];
    foreach (keywords_with_latest($pdo, $user, $projectId) as $k) {
        if (!$k['has_prev']) continue;
        $rule = $byProject[(int)$k['project_id']] ?? $global;
        $threshold = $rule ? (int)$rule['threshold'] : 5;
        $direction = $rule ? (string)$rule['direction'] : 'both';
        $kind = movement_kind($k['prev_position'], $k['latest_position'], true, $threshold, $direction);
        if ($kind === null) continue;
        $k['alert_kind'] = $kind; $k['alert_threshold'] = $threshold;
        $k['alert_change'] = change_label($k['prev_position'], $k['latest_position'], true);
        $alerts[] = $k;
    }
    usort($alerts, fn($a,$b) => strcmp((string)$b['latest_on'], (string)$a['latest_on']));
    return $alerts;
}

/** Visibility per recorded date for a project (denominator = keywords that
    have a record that date; sparse dates are labelled in the UI). */
function visibility_trend(PDO $pdo, int $projectId): array {
    $rows = fetch_all($pdo,
        'SELECT r.checked_on, r.position FROM rank_records r
         JOIN tracked_keywords k ON k.id=r.keyword_id WHERE k.project_id=?
         ORDER BY r.checked_on', [$projectId]);
    $byDate = [];
    foreach ($rows as $r) $byDate[$r['checked_on']][] = $r['position'] === null ? null : (int)$r['position'];
    $out = [];
    foreach ($byDate as $date => $positions)
        $out[] = ['label'=>$date, 'value'=>visibility_score($positions), 'n'=>count($positions)];
    return $out;
}

/* ---------------- Rank record write path ---------------- */

class RankException extends RuntimeException {}

/** Insert or replace the record for (keyword, date). Returns 'inserted'|'updated'. */
function upsert_rank_record(PDO $pdo, int $keywordId, string $checkedOn, ?int $position,
                            string $urlFound, string $source, string $notes, ?int $createdBy): string {
    if (!valid_date_str($checkedOn)) throw new RankException('Date must be a real date in YYYY-MM-DD format.');
    if ($checkedOn > today_str()) throw new RankException('Check date cannot be in the future.');
    if ($position !== null && !valid_position($position))
        throw new RankException('Position must be 1–100, or blank/NF for not found (never 0).');
    if ($urlFound !== '' && !preg_match('#^https?://#i', $urlFound))
        throw new RankException('URL found must start with http:// or https:// (or be blank).');
    $existing = fetch_one($pdo, 'SELECT id FROM rank_records WHERE keyword_id=? AND checked_on=?', [$keywordId,$checkedOn]);
    if ($existing) {
        $pdo->prepare('UPDATE rank_records SET position=?,url_found=?,source=?,notes=?,created_by=? WHERE id=?')
            ->execute([$position,$urlFound,$source,$notes,$createdBy,$existing['id']]);
        return 'updated';
    }
    $pdo->prepare('INSERT INTO rank_records (keyword_id,checked_on,position,url_found,source,notes,created_by,created_at)
                   VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$keywordId,$checkedOn,$position,$urlFound,$source,$notes,$createdBy,fmt_utc(now_utc())]);
    return 'inserted';
}

/* ---------------- CSV import / export ---------------- */

/** Parse rank CSV text. Required header: keyword,checked_on,position
    Optional: url_found,device,location,language_code,notes.
    Returns ['rows'=>[...], 'errors'=>[string,...]] with 1-based line numbers. */
function parse_rank_csv(string $text): array {
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
    $fh = fopen('php://temp', 'r+'); fwrite($fh, $text); rewind($fh);
    $header = fgetcsv($fh);
    if ($header === false) { fclose($fh); return ['rows'=>[], 'errors'=>['CSV is empty.']]; }
    $cols = [];
    foreach ($header as $i => $h) $cols[strtolower(trim((string)$h))] = $i;
    foreach (['keyword','checked_on','position'] as $req)
        if (!isset($cols[$req])) { fclose($fh); return ['rows'=>[], 'errors'=>["Missing required column: $req (header must include keyword,checked_on,position)."]]; }
    $rows = []; $errors = []; $line = 1;
    while (($r = fgetcsv($fh)) !== false) {
        $line++;
        if ($r === [null] || trim(implode('', array_map(fn($x)=>(string)$x, $r))) === '') continue;
        $get = fn(string $name) => isset($cols[$name]) ? trim((string)($r[$cols[$name]] ?? '')) : '';
        $keyword = $get('keyword'); $date = $get('checked_on');
        if ($keyword === '') { $errors[] = "Line $line: keyword is blank."; continue; }
        if (!valid_date_str($date)) { $errors[] = "Line $line: checked_on '$date' is not a valid YYYY-MM-DD date."; continue; }
        if ($date > today_str()) { $errors[] = "Line $line: checked_on $date is in the future."; continue; }
        $pos = parse_position_input($get('position'));
        if (!$pos['ok']) { $errors[] = "Line $line: position '" . $get('position') . "' is invalid (use 1–100, or blank/NF for not found; 0 is not allowed)."; continue; }
        $url = $get('url_found');
        if ($url !== '' && !preg_match('#^https?://#i', $url)) { $errors[] = "Line $line: url_found must start with http:// or https://."; continue; }
        $device = strtolower($get('device'));
        if ($device !== '' && !in_array($device, ['desktop','mobile','tablet'], true)) {
            $errors[] = "Line $line: device '$device' must be desktop, mobile or tablet."; continue;
        }
        $rows[] = ['line'=>$line,'keyword'=>$keyword,'checked_on'=>$date,'position'=>$pos['position'],
                   'url_found'=>$url,'device'=>$device,'location'=>$get('location'),
                   'language_code'=>strtolower($get('language_code')),'notes'=>$get('notes')];
    }
    fclose($fh);
    return ['rows'=>$rows, 'errors'=>$errors];
}

/** Import parsed rows into a project. Unknown keywords are reported, not
    silently created, unless $createMissing is true. URLs that do not match
    the project domain are imported but counted as mismatch warnings. */
function import_rank_rows(PDO $pdo, array $project, array $rows, bool $createMissing, int $userId): array {
    $result = ['inserted'=>0,'updated'=>0,'created_keywords'=>0,'errors'=>[],'warnings'=>[]];
    $keywords = fetch_all($pdo, 'SELECT * FROM tracked_keywords WHERE project_id=?', [(int)$project['id']]);
    foreach ($rows as $row) {
        $matches = array_values(array_filter($keywords, function ($k) use ($row) {
            if (strcasecmp($k['keyword'], $row['keyword']) !== 0) return false;
            if ($row['device'] !== '' && $k['device'] !== $row['device']) return false;
            if ($row['location'] !== '' && strcasecmp((string)$k['location'], $row['location']) !== 0) return false;
            if ($row['language_code'] !== '' && $k['language_code'] !== $row['language_code']) return false;
            return true;
        }));
        if (count($matches) > 1) {
            $result['errors'][] = "Line {$row['line']}: '{$row['keyword']}' matches " . count($matches)
                . ' tracked variants — add device/location/language_code columns to disambiguate.';
            continue;
        }
        if (!$matches) {
            if (!$createMissing) {
                $result['errors'][] = "Line {$row['line']}: keyword '{$row['keyword']}' is not tracked in this project (tick “create missing keywords” to add it).";
                continue;
            }
            $pdo->prepare('INSERT INTO tracked_keywords (project_id,keyword,device,location,country_code,language_code,search_engine,created_at)
                           VALUES (?,?,?,?,?,?,?,?)')
                ->execute([(int)$project['id'], $row['keyword'],
                    $row['device'] !== '' ? $row['device'] : 'desktop',
                    $row['location'] !== '' ? $row['location'] : (string)$project['default_location'],
                    $project['default_country'],
                    $row['language_code'] !== '' ? $row['language_code'] : $project['default_language'],
                    'google', fmt_utc(now_utc())]);
            $new = fetch_one($pdo, 'SELECT * FROM tracked_keywords WHERE id=?', [(int)$pdo->lastInsertId()]);
            $keywords[] = $new; $matches = [$new]; $result['created_keywords']++;
        }
        try {
            $how = upsert_rank_record($pdo, (int)$matches[0]['id'], $row['checked_on'], $row['position'],
                $row['url_found'], 'csv_import', $row['notes'], $userId);
            $result[$how]++;
            if ($row['url_found'] !== '' && !domain_matches($row['url_found'], (string)$project['domain']))
                $result['warnings'][] = "Line {$row['line']}: URL found does not match project domain {$project['domain']} — imported as-is, please verify.";
        } catch (RankException $ex) {
            $result['errors'][] = "Line {$row['line']}: " . $ex->getMessage();
        }
    }
    return $result;
}

function rows_to_csv(array $header, array $rows): string {
    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, $header);
    foreach ($rows as $r) fputcsv($fh, $r);
    rewind($fh); $csv = stream_get_contents($fh); fclose($fh);
    return $csv === false ? '' : $csv;
}

/* ---------------- Scheduled check queue (honest, not connected) ---------------- */

/** Queue a check for every active keyword of a project on $scheduledFor.
    Returns number newly queued (existing same-day entries are skipped). */
function enqueue_project_checks(PDO $pdo, array $project, string $scheduledFor, string $frequency): int {
    if (!valid_date_str($scheduledFor)) throw new RankException('Schedule date must be YYYY-MM-DD.');
    if (!in_array($frequency, ['manual','daily','weekly'], true)) throw new RankException('Frequency must be manual, daily or weekly.');
    $now = fmt_utc(now_utc()); $queued = 0;
    foreach (fetch_all($pdo, 'SELECT id FROM tracked_keywords WHERE project_id=? AND is_active=1', [(int)$project['id']]) as $k) {
        if (fetch_one($pdo, 'SELECT id FROM check_queue WHERE keyword_id=? AND scheduled_for=?', [$k['id'],$scheduledFor])) continue;
        $pdo->prepare('INSERT INTO check_queue (keyword_id,user_id,scheduled_for,frequency,status,detail,created_at,updated_at)
                       VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$k['id'], $project['user_id'], $scheduledFor, $frequency, 'queued',
                'Waiting for a SERP/rank data provider — none is connected in this build.', $now, $now]);
        $queued++;
    }
    return $queued;
}

/** Process due queued checks. There is NO provider adapter in this build,
    so every due check honestly becomes blocked_not_connected — no rank is
    fetched, scraped or invented. Recurring checks re-queue their next date
    so the schedule survives until a provider is connected. */
function process_queue(PDO $pdo, ?string $today = null): array {
    $today = $today ?? today_str();
    $due = fetch_all($pdo, "SELECT * FROM check_queue WHERE status='queued' AND scheduled_for<=? ORDER BY scheduled_for, id", [$today]);
    $detail = serp_configured()
        ? 'A SERP provider key exists in config.php, but no provider adapter is implemented in this build — check NOT run, no rank fetched. Implement the adapter (see README) to enable retrieval.'
        : 'No SERP/rank API is connected (no SerpApi/DataForSEO/Google key configured) — check NOT run, no rank fetched or invented. Add ranks manually or by CSV import.';
    $blocked = 0; $requeued = 0; $now = fmt_utc(now_utc());
    foreach ($due as $q) {
        $pdo->prepare("UPDATE check_queue SET status='blocked_not_connected', detail=?, updated_at=? WHERE id=?")
            ->execute([$detail, $now, $q['id']]);
        $blocked++;
        $next = next_schedule_date((string)$q['scheduled_for'], (string)$q['frequency'], $today);
        if ($next !== null && !fetch_one($pdo, 'SELECT id FROM check_queue WHERE keyword_id=? AND scheduled_for=?', [$q['keyword_id'],$next])) {
            $pdo->prepare('INSERT INTO check_queue (keyword_id,user_id,scheduled_for,frequency,status,detail,created_at,updated_at)
                           VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$q['keyword_id'], $q['user_id'], $next, $q['frequency'], 'queued',
                    'Waiting for a SERP/rank data provider — none is connected in this build.', $now, $now]);
            $requeued++;
        }
    }
    return ['blocked_not_connected'=>$blocked, 'requeued'=>$requeued];
}

/** Cron work: process the check queue (honestly blocked without a provider)
    and prune old rate-limit rows. Returns counts. */
function run_cron(PDO $pdo): array {
    $r = process_queue($pdo);
    $pdo->prepare('DELETE FROM rate_limits WHERE created_at < ?')
        ->execute([fmt_utc(now_utc()->modify('-2 days'))]);
    return $r;
}

/* ---------------- Inline SVG chart (from real stored data) ---------------- */

/** Line chart for [['label'=>..,'value'=>?float],...]. Null values break the
    line (missing snapshot / not found). $invert=true puts lower values at
    the top (rank positions: #1 is best). */
function svg_line_chart(array $points, bool $invert = false, string $unit = ''): string {
    $vals = array_filter(array_map(fn($p) => $p['value'], $points), fn($v) => $v !== null);
    if (count($points) < 1 || !$vals)
        return '<p class="muted">No chart data yet — add rank records first.</p>';
    $w = 720; $h = 220; $padL = 46; $padR = 14; $padT = 14; $padB = 34;
    $min = min($vals); $max = max($vals);
    if ($min === $max) { $min -= 1; $max += 1; }
    $span = $max - $min; $min -= $span * 0.08; $max += $span * 0.08; $span = $max - $min;
    $n = count($points);
    $x = fn(int $i) => $n === 1 ? ($padL + ($w-$padL-$padR)/2)
                                 : $padL + ($w-$padL-$padR) * $i / ($n-1);
    $y = function ($v) use ($min,$span,$h,$padT,$padB,$invert) {
        $t = ($v - $min) / $span;               // 0 at min, 1 at max
        if (!$invert) $t = 1 - $t;               // normal: bigger value higher
        return $padT + ($h-$padT-$padB) * $t;    // invert: smaller (better rank) higher
    };
    $fmt = fn($v) => rtrim(rtrim(number_format((float)$v, 1), '0'), '.');
    $svg = '<svg class="chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="Trend chart" preserveAspectRatio="none">';
    foreach ([0, 0.5, 1] as $f) {
        $gy = $padT + ($h-$padT-$padB) * $f;
        $gv = $invert ? $min + $span * $f : $max - $span * $f;
        $svg .= '<line x1="' . $padL . '" y1="' . round($gy,1) . '" x2="' . ($w-$padR) . '" y2="' . round($gy,1) . '" class="gridline"/>'
              . '<text x="' . ($padL-6) . '" y="' . round($gy+4,1) . '" text-anchor="end" class="axis">' . e($fmt($gv) . $unit) . '</text>';
    }
    // Polyline segments split on nulls.
    $segment = [];
    $flush = function () use (&$segment, &$svg) {
        if (count($segment) > 1)
            $svg .= '<polyline points="' . implode(' ', $segment) . '" class="line"/>';
        $segment = [];
    };
    foreach ($points as $i => $p) {
        if ($p['value'] === null) { $flush(); continue; }
        $segment[] = round($x($i),1) . ',' . round($y($p['value']),1);
    }
    $flush();
    foreach ($points as $i => $p) {
        if ($p['value'] !== null)
            $svg .= '<circle cx="' . round($x($i),1) . '" cy="' . round($y($p['value']),1) . '" r="3.5" class="dot">'
                  . '<title>' . e($p['label'] . ': ' . $fmt($p['value']) . $unit) . '</title></circle>';
        if ($n <= 10 || $i % (int)ceil($n/8) === 0 || $i === $n-1)
            $svg .= '<text x="' . round($x($i),1) . '" y="' . ($h-10) . '" text-anchor="middle" class="axis">'
                  . e(substr((string)$p['label'], 5)) . '</text>';
    }
    return $svg . '</svg>';
}

/* ---------------- Demo seed (fictional sample data, labelled) ---------------- */

function seed_demo(PDO $pdo): void {
    $now = fmt_utc(now_utc());
    $defaults = ['app_name'=>'RankScope Tracker (Sample)','timezone'=>'Asia/Kolkata','currency'=>'INR',
        'contact_email'=>'','sample_data'=>'1','default_alert_threshold'=>'5'];
    foreach ($defaults as $k=>$v) set_setting($pdo,$k,$v);
    $ins = function(string $sql, array $p) use ($pdo) { $pdo->prepare($sql)->execute($p); return (int)$pdo->lastInsertId(); };

    $ins('INSERT INTO users (name,email,password_hash,role,created_at) VALUES (?,?,?,?,?)',
        ['Demo Admin','admin@example.com',password_hash('Admin@12345',PASSWORD_DEFAULT),'admin',$now]);
    $uid = $ins('INSERT INTO users (name,email,password_hash,role,created_at) VALUES (?,?,?,?,?)',
        ['Demo SEO User','user@example.com',password_hash('User@12345',PASSWORD_DEFAULT),'user',$now]);
    $ins('INSERT INTO users (name,email,password_hash,role,created_at) VALUES (?,?,?,?,?)',
        ['Other Demo User','other@example.com',password_hash('Other@12345',PASSWORD_DEFAULT),'user',$now]);

    // Fictional SAMPLE project + SAMPLE rank history (source='sample').
    // These are NOT live Google results — the UI labels them everywhere.
    $pid = $ins('INSERT INTO projects (user_id,name,domain,default_location,default_language,default_country,timezone,check_frequency,created_at,updated_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?)',
        [$uid,'Example Store (Sample)','example-store.test','Mumbai, India','en','IN','Asia/Kolkata','weekly',$now,$now]);
    $pid2 = $ins('INSERT INTO projects (user_id,name,domain,default_location,default_language,default_country,timezone,check_frequency,created_at,updated_at)
                  VALUES (?,?,?,?,?,?,?,?,?,?)',
        [$uid,'Sample Fitness Blog (Sample)','sample-fitness-blog.test','Delhi, India','en','IN','Asia/Kolkata','manual',$now,$now]);

    $kwDefs = [
        // keyword, device, location, target path, positions oldest→newest (null = not found)
        ['buy running shoes online','desktop','Mumbai, India','/running-shoes', [18,16,14,12,11,9,8,6]],
        ['best running shoes','mobile','Mumbai, India','/best-running-shoes', [24,22,25,20,17,15,13,11]],
        ['trail shoes india','desktop','Pune, India','/trail-shoes', [7,6,5,6,4,3,3,2]],
        ['marathon training plan','desktop','Delhi, India','/marathon-plan', [null,48,42,39,35,31,28,24]],
        ['shoe size guide','mobile','Mumbai, India','/size-guide', [4,5,9,14,18,22,27,34]],
        ['waterproof trekking shoes','desktop','Bengaluru, India','/trekking-shoes', [45,44,null,null,38,36,34,33]],
    ];
    $today = new DateTimeImmutable(today_str(), new DateTimeZone('UTC'));
    $kwIds = [];
    foreach ($kwDefs as [$keyword,$device,$location,$path,$positions]) {
        $kid = $ins('INSERT INTO tracked_keywords (project_id,keyword,device,location,country_code,language_code,search_engine,target_url,tags,created_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$pid,$keyword,$device,$location,'IN','en','google','https://www.example-store.test'.$path,'sample',$now]);
        $kwIds[$keyword] = $kid;
        foreach ($positions as $i => $pos) {
            $date = $today->modify('-' . ((count($positions)-1-$i) * 7) . ' days')->format('Y-m-d');
            $pdo->prepare('INSERT INTO rank_records (keyword_id,checked_on,position,url_found,source,notes,created_by,created_at)
                           VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$kid,$date,$pos,$pos===null?'':'https://www.example-store.test'.$path,
                    'sample','Sample history — not live search data.',$uid,$now]);
        }
    }
    // Second small project.
    foreach ([['home workout routine',[15,13,12,10]],['protein diet chart',[30,28,null,25]]] as [$keyword,$positions]) {
        $kid = $ins('INSERT INTO tracked_keywords (project_id,keyword,device,location,country_code,language_code,search_engine,target_url,tags,created_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$pid2,$keyword,'mobile','Delhi, India','IN','en','google','https://sample-fitness-blog.test/','sample',$now]);
        foreach ($positions as $i => $pos) {
            $date = $today->modify('-' . ((count($positions)-1-$i) * 7) . ' days')->format('Y-m-d');
            $pdo->prepare('INSERT INTO rank_records (keyword_id,checked_on,position,url_found,source,notes,created_by,created_at)
                           VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$kid,$date,$pos,$pos===null?'':'https://sample-fitness-blog.test/',
                    'sample','Sample history — not live search data.',$uid,$now]);
        }
    }
    // Sample competitor with sample comparison ranks.
    $cid = $ins('INSERT INTO competitors (project_id,name,domain,created_at) VALUES (?,?,?,?)',
        [$pid,'Rival Shoes (Sample)','rival-shoes.test',$now]);
    $compRanks = ['buy running shoes online'=>[5,4],'best running shoes'=>[9,8],
                  'trail shoes india'=>[6,7],'shoe size guide'=>[12,10]];
    foreach ($compRanks as $keyword => [$prevPos,$latestPos]) {
        foreach ([7=>$prevPos, 0=>$latestPos] as $daysAgo => $pos) {
            $pdo->prepare('INSERT INTO competitor_ranks (competitor_id,keyword_id,checked_on,position,url_found,source,created_at)
                           VALUES (?,?,?,?,?,?,?)')
                ->execute([$cid,$kwIds[$keyword],$today->modify("-$daysAgo days")->format('Y-m-d'),$pos,
                    'https://rival-shoes.test/','sample',$now]);
        }
    }
    $pdo->prepare('INSERT INTO alert_rules (user_id,project_id,threshold,direction,created_at) VALUES (?,?,?,?,?)')
        ->execute([$uid,null,5,'both',$now]);
    // One honestly-blocked past check + the next weekly queued check per keyword.
    foreach ($kwIds as $kid) {
        $pdo->prepare('INSERT INTO check_queue (keyword_id,user_id,scheduled_for,frequency,status,detail,created_at,updated_at)
                       VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$kid,$uid,$today->modify('-1 day')->format('Y-m-d'),'weekly','blocked_not_connected',
                'No SERP/rank API is connected — check NOT run, no rank fetched or invented. Add ranks manually or by CSV import.',$now,$now]);
        $pdo->prepare('INSERT INTO check_queue (keyword_id,user_id,scheduled_for,frequency,status,detail,created_at,updated_at)
                       VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$kid,$uid,$today->modify('+6 days')->format('Y-m-d'),'weekly','queued',
                'Waiting for a SERP/rank data provider — none is connected in this build.',$now,$now]);
    }
    audit($pdo, 'system', 'seed_demo', 'Sample demo data created (fictional ranks, labelled sample).');
}
