<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/lib.php';

session_set_cookie_params(['httponly'=>true,'samesite'=>'Lax',
    'secure'=> (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')]);
session_start();
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self'; img-src 'self' data:");

$pdo = db();
$route = $_GET['r'] ?? 'home';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }
function check_csrf(): void {
    if (!hash_equals(csrf_token(), $_POST['csrf'] ?? '')) { http_response_code(419); exit('Invalid CSRF token. Go back and retry.'); }
}
function flash(string $msg, string $type='ok'): void { $_SESSION['flash'][] = [$type,$msg]; }
function redirect(string $r, array $q=[]): never {
    header('Location: index.php?r=' . $r . ($q ? '&' . http_build_query($q) : '')); exit;
}
function current_user(PDO $pdo): ?array {
    if (empty($_SESSION['uid'])) return null;
    $u = fetch_one($pdo,'SELECT id,name,email,role,is_active FROM users WHERE id=?',[(int)$_SESSION['uid']]);
    return ($u && (int)$u['is_active'] === 1) ? $u : null;
}
$user = current_user($pdo);
function require_login(?array $user): array { if (!$user) redirect('login'); return $user; }
function require_admin(?array $user): array {
    if (!$user) redirect('login');
    if ($user['role'] !== 'admin') { http_response_code(403); exit('Forbidden: admin only.'); }
    return $user;
}
function app_name(PDO $pdo): string { return setting($pdo,'app_name','Website Rank Tracker'); }
function cur(PDO $pdo): string { $c=setting($pdo,'currency','INR'); return $c==='INR' ? '₹' : $c; }
function require_project(PDO $pdo, array $user, int $id): array {
    $p = get_project($pdo, $id);
    if (!$p) { http_response_code(404); exit('Project not found.'); }
    if (!can_access_project($user, $p)) { http_response_code(403); exit('Forbidden: this project belongs to another account.'); }
    return $p;
}
function require_keyword(PDO $pdo, array $user, int $id): array {
    $k = get_keyword($pdo, $id);
    if (!$k) { http_response_code(404); exit('Keyword not found.'); }
    if ($user['role'] !== 'admin' && (int)$k['owner_id'] !== (int)$user['id']) {
        http_response_code(403); exit('Forbidden: this keyword belongs to another account.');
    }
    return $k;
}

function layout(PDO $pdo, ?array $user, string $title, string $body): void {
    $demo = is_demo();
    $nav = '<a href="index.php">Home</a><a href="index.php?r=pricing">Pricing</a><a href="index.php?r=faq">FAQ</a>';
    if ($user) {
        $nav .= '<a href="index.php?r=dashboard">Dashboard</a><a href="index.php?r=projects">Projects</a>'
              . '<a href="index.php?r=keywords">Keywords</a><a href="index.php?r=alerts">Alerts</a>'
              . '<a href="index.php?r=queue">Check queue</a><a href="index.php?r=import">Import</a>'
              . '<a href="index.php?r=integrations">Integrations</a>';
        if ($user['role'] === 'admin') $nav .= '<a href="index.php?r=admin">Admin</a>';
        $nav .= '<a href="index.php?r=profile">Profile</a>'
              . '<span class="who">' . e($user['name']) . ' (' . e($user['role']) . ')</span>'
              . '<form method="post" action="index.php?r=logout" class="inline">' . csrf_field()
              . '<button class="linkbtn">Log out</button></form>';
    } else {
        $nav .= '<a href="index.php?r=login">Log in</a><a class="btn small" href="index.php?r=register">Register</a>';
    }
    $flashes = '';
    foreach ($_SESSION['flash'] ?? [] as [$t,$m]) $flashes .= '<div class="flash ' . e($t) . '">' . e($m) . '</div>';
    $_SESSION['flash'] = [];
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . e($title) . ' — ' . e(app_name($pdo)) . '</title>'
       . '<meta name="description" content="Track keyword search positions by device, location and language, with rank history, visibility score, competitor comparison and movement alerts.">'
       . '<link rel="stylesheet" href="assets/style.css"></head><body>'
       . '<header><a class="brand" href="index.php">' . e(app_name($pdo)) . '</a><nav>' . $nav . '</nav></header><main>'
       . ($demo ? '<div class="banner">DEMO MODE (SQLite fallback). All rank history here is <strong>fictional sample data</strong> '
                . 'labelled “sample” — it is <strong>not live Google data</strong>. Production uses MySQL — run <a href="install.php">install.php</a>. '
                . 'SERP/rank APIs, payments and email alerts are <strong>NOT connected</strong>.</div>' : '')
       . $flashes . $body
       . '</main><footer><a href="index.php?r=privacy">Privacy</a> · <a href="index.php?r=terms">Terms</a> · '
       . '<a href="index.php?r=contact">Contact</a><br><small>Ranks are recorded from manual entry / CSV import'
       . (is_demo() ? ' / labelled sample data' : '') . '. No search engine is scraped and no live rank is invented.</small></footer>'
       . '<script src="assets/app.js" defer></script></body></html>';
}

function not_connected_note(): string {
    return '<div class="warn"><strong>Not connected:</strong> no SERP/rank API (SerpApi, DataForSEO, Google or other) '
         . 'is connected in this build, and this app never scrapes a search engine. Scheduled checks stay '
         . '<code>blocked_not_connected</code> until the owner implements a provider adapter (see Integrations). '
         . 'Until then, add ranks manually or by CSV import. Email alerts and payments are also not connected.</div>';
}
function source_tag(string $source): string {
    $label = ['sample'=>'sample data','manual'=>'manual','csv_import'=>'CSV import'][$source] ?? $source;
    return '<span class="tag ' . e($source) . '">' . e($label) . '</span>';
}
function change_html(array $k): string {
    if (!$k['has_record']) return '<span class="muted">no data</span>';
    $label = change_label($k['prev_position'], $k['latest_position'], $k['has_prev']);
    $c = position_change($k['prev_position'], $k['latest_position']);
    $class = ($c !== null && $c > 0) || str_starts_with($label, 'entered') ? 'up'
           : (($c !== null && $c < 0) || str_starts_with($label, 'dropped') ? 'down' : 'muted');
    return '<span class="' . $class . '">' . e($label) . '</span>';
}
function buckets_html(array $b): string {
    return '<div class="buckets"><span>Top 3: ' . (int)$b['top3'] . '</span>'
         . '<span>Top 10: ' . (int)$b['top10'] . '</span><span>Top 100: ' . (int)$b['top100'] . '</span>'
         . '<span>Not found: ' . (int)$b['not_found'] . '</span><span>No data: ' . (int)$b['no_data'] . '</span></div>'
         . '<p><small>Buckets use each keyword’s latest record and are cumulative (Top 10 includes Top 3). '
         . '“Not found” (checked, absent from top 100) is kept separate from “no data” (never recorded) and from position 0, which does not exist.</small></p>';
}
function stats_cards(array $s): string {
    return '<div class="grid stats">'
        . '<article class="card"><strong>' . (int)$s['keywords'] . '</strong>Tracked keywords</article>'
        . '<article class="card"><strong>' . e(number_format($s['visibility'],1)) . '</strong>Visibility score (0–100, internal index)</article>'
        . '<article class="card"><strong>' . ($s['avg_position'] === null ? '—' : e(number_format($s['avg_position'],1))) . '</strong>Average latest position (found only)</article>'
        . '<article class="card"><strong>' . (int)$s['gains'] . ' ▲ / ' . (int)$s['drops'] . ' ▼</strong>Keywords up / down vs previous record</article>'
        . '</div>' . buckets_html($s['buckets']);
}
function keyword_table(array $rows, bool $showProject = false): string {
    if (!$rows) return '<p>No keywords yet. Add one to start tracking.</p>';
    $h = '<label>Filter <input data-filter-input="kwtable" placeholder="type to filter rows"></label>'
       . '<div class="tablewrap"><table id="kwtable"><thead><tr><th>Keyword</th>'
       . ($showProject ? '<th>Project</th>' : '')
       . '<th>Device / market</th><th>Latest</th><th>Change</th><th>Checked</th><th>Source</th><th>URL found</th><th></th></tr></thead><tbody>';
    foreach ($rows as $k) {
        $mismatch = $k['latest_url'] && !domain_matches((string)$k['latest_url'], (string)$k['project_domain']);
        $h .= '<tr><td><a href="index.php?r=keyword&id=' . (int)$k['id'] . '">' . e($k['keyword']) . '</a>'
            . ((int)$k['is_active'] === 1 ? '' : ' <span class="tag">paused</span>')
            . ($k['tags'] ? '<br><small>' . e($k['tags']) . '</small>' : '') . '</td>'
            . ($showProject ? '<td><a href="index.php?r=project&id=' . (int)$k['project_id'] . '">' . e($k['project_name']) . '</a><br><small>' . e($k['project_domain']) . '</small></td>' : '')
            . '<td>' . e($k['device']) . '<br><small>' . e($k['location'] ?: '—') . ' · ' . e($k['language_code']) . ' · ' . e($k['country_code']) . ' · ' . e($k['search_engine']) . '</small></td>'
            . '<td><strong>' . e(position_label($k['latest_position'], $k['has_record'])) . '</strong></td>'
            . '<td>' . change_html($k) . ($k['has_prev'] ? '<br><small>was ' . e(position_label($k['prev_position'])) . ' on ' . e($k['prev_on']) . '</small>' : '') . '</td>'
            . '<td>' . e($k['latest_on'] ?? '—') . '</td>'
            . '<td>' . ($k['has_record'] ? source_tag((string)$k['latest_source']) : '<span class="muted">—</span>') . '</td>'
            . '<td>' . ($k['latest_url'] ? '<a href="' . e($k['latest_url']) . '" rel="noopener noreferrer" target="_blank">' . e($k['latest_url']) . '</a>'
                        . ($mismatch ? '<br><span class="down">⚠ domain mismatch</span>' : '') : '<span class="muted">—</span>') . '</td>'
            . '<td><a href="index.php?r=keyword&id=' . (int)$k['id'] . '">History</a></td></tr>';
    }
    return $h . '</tbody></table></div>';
}
function options_html(array $opts, string $sel): string {
    $h = '';
    foreach ($opts as $v => $label)
        $h .= '<option value="' . e($v) . '"' . ((string)$v === $sel ? ' selected' : '') . '>' . e($label) . '</option>';
    return $h;
}

/* ---------------- Public pages ---------------- */
function page_home(PDO $pdo, ?array $user): void {
    $demoLogins = is_demo()
        ? '<div class="card"><h3>Demo logins (sample data)</h3><p>SEO user: <code>user@example.com</code> / <code>User@12345</code><br>'
          . 'Admin: <code>admin@example.com</code> / <code>Admin@12345</code><br>'
          . 'Other user (ownership checks): <code>other@example.com</code> / <code>Other@12345</code></p></div>' : '';
    $body = '<section class="hero"><h1>Know where you rank — and how it moves</h1>'
        . '<p>Track search positions per keyword, device, location and language. Record rank history, '
        . 'see a visibility score and top-3/10/100 buckets, compare competitors, and get a movement-alerts list when positions jump or drop.</p>'
        . '<p><a class="btn" href="index.php?r=' . ($user ? 'dashboard' : 'register') . '">' . ($user ? 'Open dashboard' : 'Start tracking') . '</a> '
        . '<a class="btn ghost" href="index.php?r=pricing">See sample pricing</a></p></section>'
        . not_connected_note()
        . '<h2>How ranks get in (honestly)</h2><ol>'
        . '<li><strong>Manual entry</strong> — record a position you observed, with date and the URL found. Blank/NF means “not found”, stored separately from any number.</li>'
        . '<li><strong>CSV import</strong> — bulk-load history from a spreadsheet or an authorized data provider export.</li>'
        . '<li><strong>Scheduled checks</strong> — queue daily/weekly checks per project. Without a connected SERP API they remain '
        . '<code>blocked_not_connected</code>; nothing is scraped or invented.</li></ol>'
        . '<div class="grid">'
        . '<article class="card"><h3>Projects &amp; markets</h3><p>One project per domain, with default location, language, country and timezone. Each keyword variant pins device + location + language + engine.</p></article>'
        . '<article class="card"><h3>History, visibility, buckets</h3><p>Position-change math, an internal visibility index (100 × position<sup>-0.8</sup> averaged), top-3/10/100 buckets and SVG trend charts from your stored records.</p></article>'
        . '<article class="card"><h3>Competitors &amp; alerts</h3><p>Record competitor positions for the same keywords and compare side by side. Movements beyond your threshold (default ±5) land on the alerts list.</p></article>'
        . '</div>' . $demoLogins;
    layout($pdo,$user,'Home',$body);
}
function page_static(PDO $pdo, ?array $user, string $which): void {
    $cur = cur($pdo);
    $pages = [
      'pricing' => ['Pricing',
        '<h1>Pricing</h1><p class="warn"><strong>Sample pricing — not real pricing.</strong> '
        . 'No payment gateway is connected, so nothing can be bought or charged here. The owner must set real plans before go-live.</p>'
        . '<div class="grid">'
        . '<article class="card"><h3>Free (Sample)</h3><p><strong>' . e($cur) . ' 0/month</strong></p><ul><li>1 project / 50 keywords</li><li>Manual + CSV ranks</li><li>Movement alerts list</li></ul></article>'
        . '<article class="card"><h3>Growth (Sample)</h3><p><strong>' . e($cur) . ' 999/month</strong></p><ul><li>5 projects / 300 keywords</li><li>Competitor comparison</li><li>CSV export</li></ul></article>'
        . '<article class="card"><h3>Agency (Sample)</h3><p><strong>' . e($cur) . ' 2,499/month</strong></p><ul><li>25 projects / 2,000 keywords</li><li>Team seats (planned)</li><li>Scheduled checks once a SERP provider is connected</li></ul></article>'
        . '</div><p>Per-keyword/check tiers make sense once automated retrieval is connected; provider usage fees are separate and must be shown before purchase.</p>'],
      'faq' => ['FAQ',
        '<h1>FAQ</h1>'
        . '<h3>Where do the ranks come from?</h3><p>From you: manual entry or CSV import (for example an export from an authorized SERP data provider or Search Console). '
        . 'This build has no SERP API connected and never scrapes Google/Bing, so it cannot fetch live positions by itself.</p>'
        . '<h3>What does “Not found” mean?</h3><p>The keyword was checked and the domain was absent from the tracked top 100. It is stored as NULL — never as position 0 — '
        . 'and counted separately from keywords with no data yet.</p>'
        . '<h3>What is the visibility score?</h3><p>An internal index, not a Google metric: each latest position scores 100 × position<sup>-0.8</sup> '
        . '(#1 = 100, #3 ≈ 42, #10 ≈ 16, not found = 0), averaged across keywords with records.</p>'
        . '<h3>Why are scheduled checks “blocked_not_connected”?</h3><p>Because no provider adapter/key is configured. The queue keeps the schedule '
        . 'and re-queues recurring checks, but honestly runs nothing until the owner connects a compliant provider.</p>'
        . '<h3>Will I get email alerts?</h3><p>Not in this build — no email provider is connected. Alerts are listed in-app on the Alerts page.</p>'],
      'privacy' => ['Privacy','<h1>Privacy policy</h1><p><em>Placeholder — owner must review and replace before go-live.</em></p>'
        . '<p>We store your account details, projects, keywords and the rank records you enter or import. '
        . 'No search-engine credentials are collected and no third-party SERP provider receives your data in this build.</p>'],
      'terms' => ['Terms','<h1>Terms</h1><p><em>Placeholder — owner must review and replace before go-live.</em></p>'
        . '<p>Rank data you enter must come from sources you are authorized to use. Automated retrieval, once connected, '
        . 'must use a compliant provider or owner-authorized Search Console access — no scraping evasion.</p>'],
      'contact' => ['Contact','<h1>Contact</h1><p>' . (setting($pdo,'contact_email')
            ? 'Email: ' . e(setting($pdo,'contact_email')) : 'Contact details not configured yet (Admin → Settings).') . '</p>'],
    ];
    [$t,$b] = $pages[$which]; layout($pdo,$user,$t,$b);
}

/* ---------------- Auth ---------------- */
function page_login(PDO $pdo, ?array $user): void {
    if ($user) redirect('dashboard');
    $demo = is_demo() ? '<p><small>Demo: user@example.com / User@12345 · admin@example.com / Admin@12345</small></p>' : '';
    layout($pdo,null,'Log in','<h1>Log in</h1><form method="post" action="index.php?r=login" class="card narrow">'
        . csrf_field()
        . '<label>Email <input name="email" type="email" required autocomplete="email"></label>'
        . '<label>Password <input name="password" type="password" required autocomplete="current-password"></label>'
        . '<button class="btn">Log in</button>' . $demo
        . '<p><small>Forgot your password? Email reset is <strong>not connected</strong> in this build — ask an admin to reset it.</small></p></form>');
}
function do_login(PDO $pdo, string $ip): void {
    check_csrf();
    if (!rate_limit_ok($pdo,'login',$ip,30)) { flash('Too many login attempts. Try again later.','err'); redirect('login'); }
    $email = trim($_POST['email'] ?? '');
    $u = fetch_one($pdo,'SELECT * FROM users WHERE email=?',[$email]);
    if (!$u || (int)$u['is_active'] !== 1 || !password_verify($_POST['password'] ?? '', $u['password_hash'])) {
        audit($pdo,$email,'login_failed');
        flash('Invalid email or password.','err'); redirect('login');
    }
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id']; $_SESSION['csrf'] = bin2hex(random_bytes(32));
    audit($pdo,$u['email'],'login');
    redirect('dashboard');
}
function page_register(PDO $pdo, ?array $user): void {
    if ($user) redirect('dashboard');
    layout($pdo,null,'Register','<h1>Create account</h1><form method="post" action="index.php?r=register" class="card narrow">'
        . csrf_field()
        . '<label>Name <input name="name" required autocomplete="name"></label>'
        . '<label>Email <input name="email" type="email" required autocomplete="email"></label>'
        . '<label>Password (8+ characters) <input name="password" type="password" required minlength="8" autocomplete="new-password"></label>'
        . '<button class="btn">Register</button>'
        . '<p><small>Email verification is not connected in this build; your account is active immediately.</small></p></form>');
}
function do_register(PDO $pdo, string $ip): void {
    check_csrf();
    if (!rate_limit_ok($pdo,'register',$ip,10)) { flash('Too many registrations from this address. Try again later.','err'); redirect('register'); }
    $name = trim($_POST['name'] ?? ''); $email = trim($_POST['email'] ?? ''); $pass = $_POST['password'] ?? '';
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 8) {
        flash('Enter a name, a valid email and a password of 8+ characters.','err'); redirect('register');
    }
    if (fetch_one($pdo,'SELECT id FROM users WHERE email=?',[$email])) {
        flash('An account with that email already exists. Log in instead.','err'); redirect('register');
    }
    $pdo->prepare('INSERT INTO users (name,email,password_hash,role,created_at) VALUES (?,?,?,?,?)')
        ->execute([$name,$email,password_hash($pass,PASSWORD_DEFAULT),'user',fmt_utc(now_utc())]);
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$pdo->lastInsertId(); $_SESSION['csrf'] = bin2hex(random_bytes(32));
    audit($pdo,$email,'register');
    flash('Account created. Create your first project to start tracking.');
    redirect('projects');
}
function page_profile(PDO $pdo, array $user): void {
    $body = '<h1>Profile</h1><div class="card narrow"><p><strong>' . e($user['name']) . '</strong><br>'
        . e($user['email']) . ' · role: ' . e($user['role']) . '</p>'
        . '<form method="post" action="index.php?r=profile_name">' . csrf_field()
        . '<label>Display name <input name="name" value="' . e($user['name']) . '" required></label>'
        . '<button class="btn small">Save name</button></form>'
        . '<form method="post" action="index.php?r=profile_password">' . csrf_field()
        . '<label>Current password <input name="current_password" type="password" required autocomplete="current-password"></label>'
        . '<label>New password (8+ characters) <input name="new_password" type="password" required minlength="8" autocomplete="new-password"></label>'
        . '<button class="btn small">Change password</button></form></div>';
    layout($pdo,$user,'Profile',$body);
}

/* ---------------- Dashboard / projects ---------------- */
function user_projects(PDO $pdo, array $user): array {
    return $user['role'] === 'admin'
        ? fetch_all($pdo,'SELECT p.*, u.email AS owner_email FROM projects p JOIN users u ON u.id=p.user_id ORDER BY p.name')
        : fetch_all($pdo,'SELECT p.*, u.email AS owner_email FROM projects p JOIN users u ON u.id=p.user_id WHERE p.user_id=? ORDER BY p.name',[(int)$user['id']]);
}
function page_dashboard(PDO $pdo, array $user): void {
    $rows = keywords_with_latest($pdo, $user);
    $s = summarise_keywords($rows);
    $alerts = movement_alerts($pdo, $user);
    $queue = fetch_all($pdo,
        "SELECT q.status, COUNT(*) AS c FROM check_queue q JOIN tracked_keywords k ON k.id=q.keyword_id
         JOIN projects p ON p.id=k.project_id " . ($user['role']==='admin' ? '' : 'WHERE p.user_id=?') . ' GROUP BY q.status',
        $user['role']==='admin' ? [] : [(int)$user['id']]);
    $qCounts = []; foreach ($queue as $q) $qCounts[$q['status']] = (int)$q['c'];
    $recent = fetch_all($pdo,
        'SELECT r.*, k.keyword, p.name AS project_name, p.domain AS project_domain FROM rank_records r
         JOIN tracked_keywords k ON k.id=r.keyword_id JOIN projects p ON p.id=k.project_id '
         . ($user['role']==='admin' ? '' : 'WHERE p.user_id=?')
         . ' ORDER BY r.checked_on DESC, r.id DESC LIMIT 10',
        $user['role']==='admin' ? [] : [(int)$user['id']]);
    $body = '<h1>Dashboard</h1>' . stats_cards($s)
        . '<p><a class="btn" href="index.php?r=project_new">New project</a> '
        . '<a class="btn ghost" href="index.php?r=import">Import ranks (CSV)</a> '
        . '<a class="btn ghost" href="index.php?r=export">Export history (CSV)</a></p>'
        . '<div class="grid">'
        . '<article class="card"><h3>Movement alerts</h3><p><strong>' . count($alerts) . '</strong> keyword(s) moved beyond your threshold '
        . 'or entered/dropped out since their previous record.</p><a href="index.php?r=alerts">View alerts</a></article>'
        . '<article class="card"><h3>Scheduled checks</h3><p>Queued: <strong>' . (int)($qCounts['queued'] ?? 0) . '</strong> · '
        . 'Blocked (not connected): <strong>' . (int)($qCounts['blocked_not_connected'] ?? 0) . '</strong></p>'
        . '<a href="index.php?r=queue">View check queue</a></article>'
        . '<article class="card"><h3>Data source</h3><p>Manual entry + CSV import'
        . (is_demo() ? ' + labelled sample history' : '') . '. No SERP API is connected.</p>'
        . '<a href="index.php?r=integrations">Integration status</a></article></div>'
        . '<h2>Projects</h2>' . project_cards($pdo,$user)
        . '<h2>Recent rank records</h2>';
    if (!$recent) $body .= '<p>No rank records yet. Add a keyword, then record a position manually or import a CSV.</p>';
    else {
        $body .= '<div class="tablewrap"><table><thead><tr><th>Date</th><th>Keyword</th><th>Project</th><th>Position</th><th>Source</th><th>URL found</th></tr></thead><tbody>';
        foreach ($recent as $r)
            $body .= '<tr><td>' . e($r['checked_on']) . '</td><td>' . e($r['keyword']) . '</td><td>' . e($r['project_name']) . '</td>'
                   . '<td><strong>' . e(position_label($r['position']===null?null:(int)$r['position'])) . '</strong></td>'
                   . '<td>' . source_tag((string)$r['source']) . '</td><td>' . e($r['url_found'] ?: '—') . '</td></tr>';
        $body .= '</tbody></table></div>';
    }
    layout($pdo,$user,'Dashboard',$body);
}
function project_cards(PDO $pdo, array $user): string {
    $projects = user_projects($pdo,$user);
    if (!$projects) return '<p>No projects yet. <a href="index.php?r=project_new">Create your first project</a> (one per domain).</p>';
    $h = '<div class="grid">';
    foreach ($projects as $p) {
        $rows = keywords_with_latest($pdo,$user,(int)$p['id']);
        $s = summarise_keywords($rows);
        $h .= '<article class="card"><h3><a href="index.php?r=project&id=' . (int)$p['id'] . '">' . e($p['name']) . '</a></h3>'
            . '<p><strong>' . e($p['domain']) . '</strong><br><small>' . e($p['default_location'] ?: '—') . ' · '
            . e($p['default_language']) . ' · ' . e($p['default_country']) . ' · checks: ' . e($p['check_frequency'])
            . ($user['role']==='admin' ? ' · owner: ' . e($p['owner_email']) : '') . '</small></p>'
            . '<p>' . (int)$s['keywords'] . ' keywords · visibility <strong>' . e(number_format($s['visibility'],1)) . '</strong>'
            . ' · top 10: ' . (int)$s['buckets']['top10'] . ' · not found: ' . (int)$s['buckets']['not_found'] . '</p>'
            . '<a class="btn small" href="index.php?r=project&id=' . (int)$p['id'] . '">Open</a> '
            . '<a class="btn small ghost" href="index.php?r=competitors&project_id=' . (int)$p['id'] . '">Competitors</a></article>';
    }
    return $h . '</div>';
}
function page_projects(PDO $pdo, array $user): void {
    layout($pdo,$user,'Projects','<h1>Projects</h1><p><a class="btn" href="index.php?r=project_new">New project</a></p>'
        . project_cards($pdo,$user));
}
function project_form(array $p, string $action): string {
    return '<form method="post" action="' . e($action) . '" class="card">' . csrf_field()
        . '<label>Project name <input name="name" required value="' . e($p['name'] ?? '') . '" placeholder="e.g. My Store"></label>'
        . '<label>Domain <input name="domain" required value="' . e($p['domain'] ?? '') . '" placeholder="example.com"></label>'
        . '<label>Default location <input name="default_location" value="' . e($p['default_location'] ?? '') . '" placeholder="e.g. Mumbai, India"></label>'
        . '<label>Default language code <input name="default_language" maxlength="12" value="' . e($p['default_language'] ?? 'en') . '"></label>'
        . '<label>Default country code <input name="default_country" maxlength="2" value="' . e($p['default_country'] ?? 'IN') . '"></label>'
        . '<label>Timezone <input name="timezone" value="' . e($p['timezone'] ?? 'Asia/Kolkata') . '"></label>'
        . '<label>Scheduled-check frequency <select name="check_frequency">'
        . options_html(['manual'=>'Manual only','daily'=>'Daily','weekly'=>'Weekly'], (string)($p['check_frequency'] ?? 'weekly'))
        . '</select></label><p><small>Scheduled checks queue honestly as <code>blocked_not_connected</code> until a SERP provider is connected.</small></p>'
        . '<button class="btn">Save project</button></form>';
}
function save_project(PDO $pdo, array $user, ?int $id): void {
    check_csrf();
    $name = trim($_POST['name'] ?? '');
    $domain = normalize_domain($_POST['domain'] ?? '');
    $tz = trim($_POST['timezone'] ?? 'Asia/Kolkata');
    $freq = $_POST['check_frequency'] ?? 'weekly';
    if ($name === '' || $domain === '' || !valid_tz($tz) || !in_array($freq,['manual','daily','weekly'],true)) {
        flash('Enter a name, a valid domain (e.g. example.com), a valid timezone and a frequency.','err');
        redirect($id ? 'project_edit' : 'project_new', $id ? ['id'=>$id] : []);
    }
    $vals = [$name,$domain,trim($_POST['default_location'] ?? ''),
        strtolower(trim($_POST['default_language'] ?? 'en')) ?: 'en',
        strtoupper(trim($_POST['default_country'] ?? 'IN')) ?: 'IN',$tz,$freq];
    if ($id) {
        require_project($pdo,$user,$id);
        $pdo->prepare('UPDATE projects SET name=?,domain=?,default_location=?,default_language=?,default_country=?,timezone=?,check_frequency=?,updated_at=? WHERE id=?')
            ->execute([...$vals, fmt_utc(now_utc()), $id]);
        audit($pdo,$user['email'],'project_update',"$name ($domain)");
        flash('Project saved.'); redirect('project',['id'=>$id]);
    }
    $now = fmt_utc(now_utc());
    $pdo->prepare('INSERT INTO projects (user_id,name,domain,default_location,default_language,default_country,timezone,check_frequency,created_at,updated_at)
                   VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([(int)$user['id'],...$vals,$now,$now]);
    $newId = (int)$pdo->lastInsertId();
    audit($pdo,$user['email'],'project_create',"$name ($domain)");
    flash('Project created. Add tracked keywords next.');
    redirect('project',['id'=>$newId]);
}
function page_project(PDO $pdo, array $user): void {
    $p = require_project($pdo,$user,(int)($_GET['id'] ?? 0));
    $rows = keywords_with_latest($pdo,$user,(int)$p['id']);
    $s = summarise_keywords($rows);
    $trend = visibility_trend($pdo,(int)$p['id']);
    $competitors = fetch_all($pdo,'SELECT * FROM competitors WHERE project_id=? ORDER BY name',[(int)$p['id']]);
    $body = '<h1>' . e($p['name']) . '</h1><p><strong>' . e($p['domain']) . '</strong> · '
        . e($p['default_location'] ?: '—') . ' · ' . e($p['default_language']) . ' · ' . e($p['default_country'])
        . ' · ' . e($p['timezone']) . ' · scheduled checks: ' . e($p['check_frequency']) . '</p>'
        . '<div class="subnav"><a href="index.php?r=keyword_new&project_id=' . (int)$p['id'] . '">Add keyword</a>'
        . '<a href="index.php?r=import&project_id=' . (int)$p['id'] . '">Import CSV</a>'
        . '<a href="index.php?r=export&project_id=' . (int)$p['id'] . '">Export history CSV</a>'
        . '<a href="index.php?r=competitors&project_id=' . (int)$p['id'] . '">Competitors (' . count($competitors) . ')</a>'
        . '<a href="index.php?r=alerts&project_id=' . (int)$p['id'] . '">Alerts</a>'
        . '<a href="index.php?r=project_edit&id=' . (int)$p['id'] . '">Edit project</a></div>'
        . stats_cards($s)
        . '<h2>Visibility trend</h2>' . svg_line_chart($trend,false)
        . '<p><small>Visibility per recorded date, averaged over the keywords recorded that date '
        . '(hover a point for the date/value). Dates with few records are not directly comparable.</small></p>'
        . '<h2>Tracked keywords</h2>' . keyword_table($rows)
        . '<h2>Schedule checks</h2><form method="post" action="index.php?r=queue_schedule" class="card">' . csrf_field()
        . '<input type="hidden" name="project_id" value="' . (int)$p['id'] . '">'
        . '<label>First check date <input type="date" name="scheduled_for" required value="' . e(today_str()) . '"></label>'
        . '<label>Frequency <select name="frequency">' . options_html(['manual'=>'Once (manual)','daily'=>'Daily','weekly'=>'Weekly'], (string)$p['check_frequency']) . '</select></label>'
        . '<button class="btn small">Queue checks for all active keywords</button>'
        . '<p><small>Queued checks are processed by cron (<code>php scripts/cron.php</code>) or “Process due checks” on the queue page. '
        . 'Without a connected SERP API they become <code>blocked_not_connected</code> — no rank is fetched or invented.</small></p></form>'
        . '<form method="post" action="index.php?r=project_delete" data-confirm="Delete this project, its keywords, history, competitors and queue? This cannot be undone.">'
        . csrf_field() . '<input type="hidden" name="id" value="' . (int)$p['id'] . '">'
        . '<button class="btn small danger">Delete project</button></form>';
    layout($pdo,$user,$p['name'],$body);
}

/* ---------------- Keywords ---------------- */
function keyword_form(array $k, array $project, string $action): string {
    return '<form method="post" action="' . e($action) . '" class="card">' . csrf_field()
        . '<input type="hidden" name="project_id" value="' . (int)$project['id'] . '">'
        . '<label>Keyword <input name="keyword" required value="' . e($k['keyword'] ?? '') . '" placeholder="e.g. buy running shoes online"></label>'
        . '<label>Device <select name="device">' . options_html(['desktop'=>'Desktop','mobile'=>'Mobile','tablet'=>'Tablet'], (string)($k['device'] ?? 'desktop')) . '</select></label>'
        . '<label>Location <input name="location" value="' . e($k['location'] ?? $project['default_location']) . '" placeholder="e.g. Mumbai, India"></label>'
        . '<label>Country code <input name="country_code" maxlength="2" value="' . e($k['country_code'] ?? $project['default_country']) . '"></label>'
        . '<label>Language code <input name="language_code" maxlength="12" value="' . e($k['language_code'] ?? $project['default_language']) . '"></label>'
        . '<label>Search engine <select name="search_engine">' . options_html(['google'=>'Google','bing'=>'Bing','duckduckgo'=>'DuckDuckGo','other'=>'Other'], (string)($k['search_engine'] ?? 'google')) . '</select></label>'
        . '<label>Target URL (optional) <input name="target_url" value="' . e($k['target_url'] ?? '') . '" placeholder="https://' . e($project['domain']) . '/page"></label>'
        . '<label>Tags (optional) <input name="tags" value="' . e($k['tags'] ?? '') . '" placeholder="e.g. transactional, core"></label>'
        . '<label class="check"><input type="checkbox" name="is_active" value="1"' . ((int)($k['is_active'] ?? 1)===1?' checked':'') . '> Active (included in scheduled checks)</label>'
        . '<button class="btn">Save keyword</button></form>';
}
function save_keyword(PDO $pdo, array $user, ?int $id): void {
    check_csrf();
    $project = require_project($pdo,$user,(int)($_POST['project_id'] ?? 0));
    $keyword = trim($_POST['keyword'] ?? '');
    $device = $_POST['device'] ?? 'desktop';
    $engine = $_POST['search_engine'] ?? 'google';
    $target = trim($_POST['target_url'] ?? '');
    if ($keyword === '' || !in_array($device,['desktop','mobile','tablet'],true)
        || !in_array($engine,['google','bing','duckduckgo','other'],true)
        || ($target !== '' && !preg_match('#^https?://#i',$target))) {
        flash('Enter a keyword, valid device/engine, and an http(s) target URL or none.','err');
        redirect($id ? 'keyword_edit' : 'keyword_new', $id ? ['id'=>$id] : ['project_id'=>(int)$project['id']]);
    }
    $vals = [$keyword,$device,trim($_POST['location'] ?? ''),
        strtoupper(trim($_POST['country_code'] ?? 'IN')) ?: 'IN',
        strtolower(trim($_POST['language_code'] ?? 'en')) ?: 'en',
        $engine,$target,trim($_POST['tags'] ?? ''), isset($_POST['is_active']) ? 1 : 0];
    try {
        if ($id) {
            require_keyword($pdo,$user,$id);
            $pdo->prepare('UPDATE tracked_keywords SET keyword=?,device=?,location=?,country_code=?,language_code=?,search_engine=?,target_url=?,tags=?,is_active=? WHERE id=?')
                ->execute([...$vals,$id]);
            flash('Keyword saved.'); redirect('keyword',['id'=>$id]);
        }
        $pdo->prepare('INSERT INTO tracked_keywords (project_id,keyword,device,location,country_code,language_code,search_engine,target_url,tags,is_active,created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([(int)$project['id'],...$vals,fmt_utc(now_utc())]);
        $newId = (int)$pdo->lastInsertId();
        audit($pdo,$user['email'],'keyword_create',$keyword);
        flash('Keyword added. Record its first position below.');
        redirect('keyword',['id'=>$newId]);
    } catch (PDOException) {
        flash('That exact keyword variant (device/location/language/engine) is already tracked in this project.','err');
        redirect('project',['id'=>(int)$project['id']]);
    }
}
function page_keywords(PDO $pdo, array $user): void {
    $projectId = (int)($_GET['project_id'] ?? 0);
    if ($projectId) require_project($pdo,$user,$projectId);
    $rows = keywords_with_latest($pdo,$user,$projectId);
    $body = '<h1>Tracked keywords</h1>' . stats_cards(summarise_keywords($rows)) . keyword_table($rows,true);
    layout($pdo,$user,'Keywords',$body);
}
function page_keyword(PDO $pdo, array $user): void {
    $k = require_keyword($pdo,$user,(int)($_GET['id'] ?? 0));
    $history = fetch_all($pdo,'SELECT * FROM rank_records WHERE keyword_id=? ORDER BY checked_on DESC, id DESC',[(int)$k['id']]);
    $chartPoints = [];
    foreach (array_reverse($history) as $r)
        $chartPoints[] = ['label'=>$r['checked_on'],'value'=>$r['position']===null?null:(float)$r['position']];
    $body = '<p><a href="index.php?r=project&id=' . (int)$k['project_id'] . '">← ' . e($k['project_name']) . '</a> (' . e($k['project_domain']) . ')</p>'
        . '<h1>' . e($k['keyword']) . '</h1><p>' . e($k['device']) . ' · ' . e($k['location'] ?: '—') . ' · '
        . e($k['language_code']) . ' · ' . e($k['country_code']) . ' · ' . e($k['search_engine'])
        . ($k['target_url'] ? ' · target: ' . e($k['target_url']) : '')
        . ((int)$k['is_active']===1 ? '' : ' · <span class="tag">paused</span>') . '</p>'
        . '<div class="subnav"><a href="index.php?r=keyword_edit&id=' . (int)$k['id'] . '">Edit keyword</a>'
        . '<a href="index.php?r=competitors&project_id=' . (int)$k['project_id'] . '">Competitor comparison</a></div>'
        . '<h2>Position history</h2>' . svg_line_chart($chartPoints,true)
        . '<p><small>Lower is better (#1 at the top). Gaps mean “not found” or no snapshot that date — never position 0.</small></p>'
        . '<h2>Record a rank (manual entry)</h2>'
        . '<form method="post" action="index.php?r=record_add" class="card">' . csrf_field()
        . '<input type="hidden" name="keyword_id" value="' . (int)$k['id'] . '">'
        . '<label>Check date <input type="date" name="checked_on" required value="' . e(today_str()) . '" max="' . e(today_str()) . '"></label>'
        . '<label>Position (1–100, or blank / NF = not found) <input name="position" placeholder="e.g. 7 or NF"></label>'
        . '<label>URL found <input name="url_found" placeholder="https://' . e($k['project_domain']) . '/page"></label>'
        . '<label>Notes <input name="notes" placeholder="e.g. checked in incognito, Mumbai"></label>'
        . '<button class="btn small">Save rank record</button>'
        . '<p><small>One record per keyword per date; saving the same date again replaces it. '
        . 'Only enter positions from sources you are authorized to use.</small></p></form>'
        . '<h2>History records</h2>';
    if (!$history) $body .= '<p>No records yet for this keyword.</p>';
    else {
        $body .= '<div class="tablewrap"><table><thead><tr><th>Date</th><th>Position</th><th>Change vs previous</th><th>Source</th><th>URL found</th><th>Notes</th><th></th></tr></thead><tbody>';
        foreach ($history as $i => $r) {
            $prev = $history[$i+1] ?? null;
            $pos = $r['position']===null?null:(int)$r['position'];
            $prevPos = $prev===null||$prev['position']===null?null:(int)$prev['position'];
            $mismatch = $r['url_found'] && !domain_matches((string)$r['url_found'], (string)$k['project_domain']);
            $body .= '<tr><td>' . e($r['checked_on']) . '</td><td><strong>' . e(position_label($pos)) . '</strong></td>'
                . '<td>' . e(change_label($prevPos,$pos,$prev!==null)) . '</td>'
                . '<td>' . source_tag((string)$r['source']) . '</td>'
                . '<td>' . ($r['url_found'] ? e($r['url_found']) . ($mismatch ? '<br><span class="down">⚠ domain mismatch</span>' : '') : '—') . '</td>'
                . '<td>' . e($r['notes'] ?: '—') . '</td>'
                . '<td><form method="post" action="index.php?r=record_delete" data-confirm="Delete this rank record?">'
                . csrf_field() . '<input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                . '<button class="btn small danger">Delete</button></form></td></tr>';
        }
        $body .= '</tbody></table></div>';
    }
    $body .= '<form method="post" action="index.php?r=keyword_delete" data-confirm="Delete this keyword and its whole history?">'
        . csrf_field() . '<input type="hidden" name="id" value="' . (int)$k['id'] . '">'
        . '<button class="btn small danger">Delete keyword</button></form>';
    layout($pdo,$user,$k['keyword'],$body);
}

/* ---------------- Import / export ---------------- */
function page_import(PDO $pdo, array $user, ?array $report = null): void {
    $projects = user_projects($pdo,$user);
    if (!$projects) {
        layout($pdo,$user,'Import','<h1>Import ranks (CSV)</h1><p>Create a <a href="index.php?r=project_new">project</a> first.</p>');
        return;
    }
    $sel = (int)($_GET['project_id'] ?? $_POST['project_id'] ?? $projects[0]['id']);
    $opts = '';
    foreach ($projects as $p)
        $opts .= '<option value="' . (int)$p['id'] . '"' . ((int)$p['id']===$sel?' selected':'') . '>'
               . e($p['name'] . ' (' . $p['domain'] . ')') . '</option>';
    $body = '<h1>Import ranks (CSV)</h1>'
        . '<p>Header row required: <code>keyword,checked_on,position</code>. Optional columns: '
        . '<code>url_found,device,location,language_code,notes</code>. Position is 1–100, or blank/<code>NF</code> for not found (0 is rejected). '
        . 'One record per keyword per date — re-importing a date replaces it. Use this for exports from an authorized data provider.</p>'
        . '<pre>keyword,checked_on,position,url_found,device,location
buy running shoes online,' . e(today_str()) . ',6,https://example.com/shoes,desktop,"Mumbai, India"
best running shoes,' . e(today_str()) . ',NF,,mobile,"Mumbai, India"</pre>';
    if ($report !== null) {
        $body .= '<div class="card"><h3>Import report</h3><p>Inserted: <strong>' . (int)$report['inserted'] . '</strong> · '
            . 'Updated: <strong>' . (int)$report['updated'] . '</strong> · Keywords created: <strong>' . (int)$report['created_keywords'] . '</strong></p>';
        foreach ($report['warnings'] as $w) $body .= '<p class="warn">⚠ ' . e($w) . '</p>';
        foreach ($report['errors'] as $er) $body .= '<p class="flash err">' . e($er) . '</p>';
        $body .= '</div>';
    }
    $body .= '<form method="post" action="index.php?r=import" enctype="multipart/form-data" class="card">' . csrf_field()
        . '<label>Project <select name="project_id">' . $opts . '</select></label>'
        . '<label>CSV file (max 1 MB) <input type="file" name="csv_file" accept=".csv,.txt,text/csv"></label>'
        . '<label>…or paste CSV <textarea name="csv_text" rows="8" placeholder="keyword,checked_on,position,url_found"></textarea></label>'
        . '<label class="check"><input type="checkbox" name="create_missing" value="1"> Create missing keywords (with project defaults)</label>'
        . '<button class="btn">Import</button></form>';
    layout($pdo,$user,'Import ranks',$body);
}
function do_import(PDO $pdo, array $user): void {
    check_csrf();
    $project = require_project($pdo,$user,(int)($_POST['project_id'] ?? 0));
    $text = trim($_POST['csv_text'] ?? '');
    if (!empty($_FILES['csv_file']['tmp_name']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
        if ((int)$_FILES['csv_file']['size'] > 1024*1024) { flash('CSV file is larger than 1 MB.','err'); redirect('import',['project_id'=>(int)$project['id']]); }
        $text = (string)file_get_contents($_FILES['csv_file']['tmp_name']);
    }
    if (trim($text) === '') { flash('Choose a CSV file or paste CSV text.','err'); redirect('import',['project_id'=>(int)$project['id']]); }
    $parsed = parse_rank_csv($text);
    $report = import_rank_rows($pdo,$project,$parsed['rows'],isset($_POST['create_missing']),(int)$user['id']);
    $report['errors'] = array_merge($parsed['errors'],$report['errors']);
    audit($pdo,$user['email'],'csv_import',
        $project['domain'] . ": {$report['inserted']} inserted, {$report['updated']} updated, " . count($report['errors']) . ' errors');
    page_import($pdo,$user,$report);
}
function do_export(PDO $pdo, array $user): void {
    $projectId = (int)($_GET['project_id'] ?? 0);
    if ($projectId) require_project($pdo,$user,$projectId);
    $sql = 'SELECT p.name AS project, p.domain, k.keyword, k.device, k.location, k.country_code, k.language_code,
                   k.search_engine, r.checked_on, r.position, r.url_found, r.source, r.notes
            FROM rank_records r JOIN tracked_keywords k ON k.id=r.keyword_id JOIN projects p ON p.id=k.project_id WHERE 1=1';
    $params = [];
    if ($user['role'] !== 'admin') { $sql .= ' AND p.user_id=?'; $params[] = (int)$user['id']; }
    if ($projectId) { $sql .= ' AND p.id=?'; $params[] = $projectId; }
    $sql .= ' ORDER BY p.name, k.keyword, r.checked_on';
    $rows = [];
    foreach (fetch_all($pdo,$sql,$params) as $r)
        $rows[] = [$r['project'],$r['domain'],$r['keyword'],$r['device'],$r['location'],$r['country_code'],
            $r['language_code'],$r['search_engine'],$r['checked_on'],
            $r['position']===null?'NF':(int)$r['position'],$r['url_found'],$r['source'],$r['notes']];
    $csv = rows_to_csv(['project','domain','keyword','device','location','country_code','language_code',
        'search_engine','checked_on','position','url_found','source','notes'],$rows);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rank-history-' . today_str() . '.csv"');
    echo $csv; exit;
}

/* ---------------- Competitors ---------------- */
function page_competitors(PDO $pdo, array $user): void {
    $project = require_project($pdo,$user,(int)($_GET['project_id'] ?? 0));
    $competitors = fetch_all($pdo,'SELECT * FROM competitors WHERE project_id=? ORDER BY name',[(int)$project['id']]);
    $keywords = keywords_with_latest($pdo,$user,(int)$project['id']);
    // Latest competitor position per (competitor, keyword).
    $latest = [];
    foreach ($competitors as $c) {
        $rows = fetch_all($pdo,
            'SELECT keyword_id, position, checked_on, source FROM competitor_ranks
             WHERE competitor_id=? ORDER BY checked_on DESC, id DESC',[(int)$c['id']]);
        foreach ($rows as $r)
            if (!isset($latest[(int)$c['id']][(int)$r['keyword_id']])) $latest[(int)$c['id']][(int)$r['keyword_id']] = $r;
    }
    $body = '<p><a href="index.php?r=project&id=' . (int)$project['id'] . '">← ' . e($project['name']) . '</a></p>'
        . '<h1>Competitor comparison</h1><p>Your domain: <strong>' . e($project['domain']) . '</strong>. '
        . 'Competitor positions are recorded manually (or sample data in demo) for the same keyword variants — no live SERP is fetched.</p>';
    if ($competitors && $keywords) {
        $body .= '<div class="tablewrap"><table><thead><tr><th>Keyword</th><th>You (' . e($project['domain']) . ')</th>';
        foreach ($competitors as $c) $body .= '<th>' . e($c['name']) . '<br><small>' . e($c['domain']) . '</small></th>';
        $body .= '</tr></thead><tbody>';
        foreach ($keywords as $k) {
            $body .= '<tr><td><a href="index.php?r=keyword&id=' . (int)$k['id'] . '">' . e($k['keyword']) . '</a>'
                   . '<br><small>' . e($k['device']) . ' · ' . e($k['location']) . '</small></td>'
                   . '<td><strong>' . e(position_label($k['latest_position'],$k['has_record'])) . '</strong>'
                   . ($k['has_record'] ? '<br><small>' . e($k['latest_on']) . ' · ' . e($k['latest_source']) . '</small>' : '') . '</td>';
            foreach ($competitors as $c) {
                $r = $latest[(int)$c['id']][(int)$k['id']] ?? null;
                if (!$r) { $body .= '<td><span class="muted">no data</span></td>'; continue; }
                $pos = $r['position']===null?null:(int)$r['position'];
                $verdict = '';
                if ($pos !== null && $k['latest_position'] !== null)
                    $verdict = $pos < $k['latest_position'] ? '<br><span class="down">ahead of you</span>'
                             : ($pos > $k['latest_position'] ? '<br><span class="up">behind you</span>' : '<br><span class="muted">tied</span>');
                $body .= '<td><strong>' . e(position_label($pos)) . '</strong>' . $verdict
                       . '<br><small>' . e($r['checked_on']) . ' · ' . e($r['source']) . '</small></td>';
            }
            $body .= '</tr>';
        }
        $body .= '</tbody></table></div>';
        // Visibility comparison over keywords each side has recorded.
        $ownPositions = [];
        foreach ($keywords as $k) if ($k['has_record']) $ownPositions[] = $k['latest_position'];
        $body .= '<h2>Visibility comparison</h2><div class="buckets"><span>You: ' . e(number_format(visibility_score($ownPositions),1)) . '</span>';
        foreach ($competitors as $c) {
            $positions = [];
            foreach ($latest[(int)$c['id']] ?? [] as $r) $positions[] = $r['position']===null?null:(int)$r['position'];
            $body .= '<span>' . e($c['name']) . ': ' . e(number_format(visibility_score($positions),1))
                   . ' <small>(' . count($positions) . ' keywords)</small></span>';
        }
        $body .= '</div><p><small>Same internal visibility index for every domain; denominators differ when a competitor has fewer recorded keywords.</small></p>';
    } elseif (!$competitors) {
        $body .= '<p>No competitors yet. Add one below, then record their positions per keyword.</p>';
    }
    $kwOpts = ''; foreach ($keywords as $k) $kwOpts .= '<option value="' . (int)$k['id'] . '">' . e($k['keyword'] . ' (' . $k['device'] . ', ' . $k['location'] . ')') . '</option>';
    $compOpts = ''; foreach ($competitors as $c) $compOpts .= '<option value="' . (int)$c['id'] . '">' . e($c['name'] . ' (' . $c['domain'] . ')') . '</option>';
    $body .= '<div class="grid"><form method="post" action="index.php?r=competitor_add" class="card">' . csrf_field()
        . '<input type="hidden" name="project_id" value="' . (int)$project['id'] . '"><h3>Add competitor</h3>'
        . '<label>Name <input name="name" required placeholder="e.g. Rival Store"></label>'
        . '<label>Domain <input name="domain" required placeholder="rival.example.com"></label>'
        . '<button class="btn small">Add competitor</button></form>';
    if ($competitors && $keywords)
        $body .= '<form method="post" action="index.php?r=competitor_rank_add" class="card">' . csrf_field()
            . '<input type="hidden" name="project_id" value="' . (int)$project['id'] . '"><h3>Record competitor rank</h3>'
            . '<label>Competitor <select name="competitor_id">' . $compOpts . '</select></label>'
            . '<label>Keyword <select name="keyword_id">' . $kwOpts . '</select></label>'
            . '<label>Check date <input type="date" name="checked_on" required value="' . e(today_str()) . '" max="' . e(today_str()) . '"></label>'
            . '<label>Position (1–100, or blank/NF) <input name="position" placeholder="e.g. 4 or NF"></label>'
            . '<label>URL found <input name="url_found" placeholder="https://rival.example.com/page"></label>'
            . '<button class="btn small">Save competitor rank</button></form>';
    $body .= '</div>';
    foreach ($competitors as $c)
        $body .= '<form method="post" action="index.php?r=competitor_delete" class="inline" data-confirm="Delete competitor ' . e($c['name']) . ' and its recorded ranks?">'
            . csrf_field() . '<input type="hidden" name="id" value="' . (int)$c['id'] . '">'
            . '<button class="btn small danger">Delete ' . e($c['name']) . '</button></form> ';
    layout($pdo,$user,'Competitors',$body);
}

/* ---------------- Alerts ---------------- */
function page_alerts(PDO $pdo, array $user): void {
    $projectId = (int)($_GET['project_id'] ?? 0);
    if ($projectId) require_project($pdo,$user,$projectId);
    $alerts = movement_alerts($pdo,$user,$projectId);
    $projects = user_projects($pdo,$user);
    $opts = '<option value="0">All my projects</option>';
    foreach ($projects as $p)
        $opts .= '<option value="' . (int)$p['id'] . '"' . ((int)$p['id']===$projectId?' selected':'') . '>' . e($p['name']) . '</option>';
    $rule = fetch_one($pdo,'SELECT * FROM alert_rules WHERE user_id=? AND project_id ' . ($projectId ? '=?' : 'IS NULL'),
        $projectId ? [(int)$user['id'],$projectId] : [(int)$user['id']]);
    $body = '<h1>Movement alerts</h1>'
        . '<p>Keywords whose latest record moved at least your threshold vs the previous record, '
        . 'or entered / dropped out of the top 100. Email alerts are <strong>not connected</strong> — this list is the alert surface.</p>'
        . '<form method="post" action="index.php?r=alert_rule_save" class="card">' . csrf_field()
        . '<label>Rule applies to <select name="project_id">' . $opts . '</select></label>'
        . '<label>Threshold (positions) <input type="number" name="threshold" min="1" max="100" required value="' . (int)($rule['threshold'] ?? 5) . '"></label>'
        . '<label>Direction <select name="direction">' . options_html(['both'=>'Gains and drops','gain'=>'Gains only','drop'=>'Drops only'], (string)($rule['direction'] ?? 'both')) . '</select></label>'
        . '<button class="btn small">Save alert rule</button></form>';
    if (!$alerts) $body .= '<p>No movements beyond the current threshold. 🎉 (Or not enough history yet — alerts need at least two records per keyword.)</p>';
    else {
        $body .= '<div class="tablewrap"><table><thead><tr><th>Alert</th><th>Keyword</th><th>Project</th><th>Move</th><th>Latest</th><th>Previous</th><th>Source</th></tr></thead><tbody>';
        foreach ($alerts as $a)
            $body .= '<tr><td><span class="tag ' . e($a['alert_kind']) . '">' . e($a['alert_kind']) . '</span></td>'
                . '<td><a href="index.php?r=keyword&id=' . (int)$a['id'] . '">' . e($a['keyword']) . '</a><br><small>' . e($a['device']) . ' · ' . e($a['location']) . '</small></td>'
                . '<td>' . e($a['project_name']) . '</td><td>' . change_html($a) . '</td>'
                . '<td><strong>' . e(position_label($a['latest_position'])) . '</strong><br><small>' . e($a['latest_on']) . '</small></td>'
                . '<td>' . e(position_label($a['prev_position'])) . '<br><small>' . e($a['prev_on']) . '</small></td>'
                . '<td>' . source_tag((string)$a['latest_source']) . '</td></tr>';
        $body .= '</tbody></table></div>';
    }
    layout($pdo,$user,'Movement alerts',$body);
}

/* ---------------- Check queue ---------------- */
function page_queue(PDO $pdo, array $user): void {
    $rows = fetch_all($pdo,
        'SELECT q.*, k.keyword, k.device, k.location, p.name AS project_name, p.domain AS project_domain
         FROM check_queue q JOIN tracked_keywords k ON k.id=q.keyword_id JOIN projects p ON p.id=k.project_id '
         . ($user['role']==='admin' ? '' : 'WHERE p.user_id=?')
         . ' ORDER BY q.scheduled_for DESC, q.id DESC LIMIT 100',
        $user['role']==='admin' ? [] : [(int)$user['id']]);
    $body = '<h1>Scheduled check queue</h1>' . not_connected_note()
        . '<form method="post" action="index.php?r=queue_process" class="card">' . csrf_field()
        . '<p>Process all due checks now (same work as <code>php scripts/cron.php</code>). '
        . 'Due checks will be marked <code>blocked_not_connected</code> and recurring ones re-queued.</p>'
        . '<button class="btn small">Process due checks</button></form>';
    if (!$rows) $body .= '<p>Queue is empty. Schedule checks from a project page.</p>';
    else {
        $body .= '<div class="tablewrap"><table><thead><tr><th>Scheduled</th><th>Keyword</th><th>Project</th><th>Frequency</th><th>Status</th><th>Detail</th><th></th></tr></thead><tbody>';
        foreach ($rows as $q)
            $body .= '<tr><td>' . e($q['scheduled_for']) . '</td><td>' . e($q['keyword']) . '<br><small>' . e($q['device']) . ' · ' . e($q['location']) . '</small></td>'
                . '<td>' . e($q['project_name']) . '<br><small>' . e($q['project_domain']) . '</small></td>'
                . '<td>' . e($q['frequency']) . '</td><td><span class="tag ' . e($q['status']) . '">' . e($q['status']) . '</span></td>'
                . '<td><small>' . e($q['detail']) . '</small></td>'
                . '<td>' . ($q['status']==='queued'
                    ? '<form method="post" action="index.php?r=queue_cancel">' . csrf_field()
                      . '<input type="hidden" name="id" value="' . (int)$q['id'] . '"><button class="btn small danger">Cancel</button></form>' : '')
                . '</td></tr>';
        $body .= '</tbody></table></div><p><small>Showing the latest 100 queue entries.</small></p>';
    }
    layout($pdo,$user,'Check queue',$body);
}

/* ---------------- Integrations / admin ---------------- */
function page_integrations(PDO $pdo, array $user): void {
    $body = '<h1>Integrations</h1>' . not_connected_note()
        . '<div class="grid">'
        . '<article class="card"><h3>SERP / rank API</h3><p><span class="tag blocked_not_connected">not connected</span></p>'
        . '<p>No SerpApi, DataForSEO or Google adapter is implemented, and this app never scrapes a search engine. '
        . 'To enable automated retrieval the owner must: pick a compliant provider (or owner-authorized Search Console), '
        . 'add its key to <code>config.php</code> (<code>serp_provider</code>/<code>serp_api_key</code>, server-side only), '
        . 'and implement the adapter in <code>process_queue()</code> — see README. A key alone does not enable retrieval.</p></article>'
        . '<article class="card"><h3>Email alerts</h3><p><span class="tag blocked_not_connected">not connected</span></p>'
        . '<p>Movement alerts are listed in-app only. Connect an SMTP/transactional provider before promising email delivery.</p></article>'
        . '<article class="card"><h3>Payments</h3><p><span class="tag blocked_not_connected">not connected</span></p>'
        . '<p>Pricing shown is sample pricing. No checkout exists and nothing is charged. Connect an authorized gateway with verified webhooks before selling plans.</p></article>'
        . '<article class="card"><h3>Working today</h3><p><span class="tag gain">connected (local)</span></p>'
        . '<p>Projects, keyword variants, manual rank entry, CSV import/export, visibility &amp; buckets, competitor comparison, '
        . 'movement alerts, scheduled-check queue (honestly blocked), cron, accounts and admin.</p></article></div>';
    layout($pdo,$user,'Integrations',$body);
}
function page_admin(PDO $pdo, array $user): void {
    require_admin($user);
    $users = fetch_all($pdo,'SELECT id,name,email,role,is_active,created_at FROM users ORDER BY id');
    $counts = [];
    foreach (['projects','tracked_keywords','rank_records','check_queue'] as $t)
        $counts[$t] = (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
    $audit = fetch_all($pdo,'SELECT * FROM audit_logs ORDER BY id DESC LIMIT 30');
    $body = '<h1>Admin</h1><div class="grid stats">'
        . '<article class="card"><strong>' . count($users) . '</strong>Users</article>'
        . '<article class="card"><strong>' . $counts['projects'] . '</strong>Projects</article>'
        . '<article class="card"><strong>' . $counts['tracked_keywords'] . '</strong>Keywords</article>'
        . '<article class="card"><strong>' . $counts['rank_records'] . '</strong>Rank records</article></div>'
        . not_connected_note()
        . '<h2>Settings</h2><form method="post" action="index.php?r=admin_settings" class="card">' . csrf_field()
        . '<label>App / brand name <input name="app_name" required value="' . e(app_name($pdo)) . '"></label>'
        . '<label>Default timezone <input name="timezone" required value="' . e(setting($pdo,'timezone','Asia/Kolkata')) . '"></label>'
        . '<label>Currency code (sample pricing) <input name="currency" maxlength="8" value="' . e(cur($pdo)) . '"></label>'
        . '<label>Contact email <input name="contact_email" type="email" value="' . e(setting($pdo,'contact_email')) . '"></label>'
        . '<label>Default alert threshold <input type="number" name="default_alert_threshold" min="1" max="100" value="' . e(setting($pdo,'default_alert_threshold','5')) . '"></label>'
        . '<button class="btn small">Save settings</button></form>'
        . '<h2>Users</h2><div class="tablewrap"><table><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Active</th><th>Created (UTC)</th><th></th></tr></thead><tbody>';
    foreach ($users as $u)
        $body .= '<tr><td>' . e($u['name']) . '</td><td>' . e($u['email']) . '</td><td>' . e($u['role']) . '</td>'
            . '<td>' . ((int)$u['is_active']===1?'yes':'no') . '</td><td>' . e($u['created_at']) . '</td>'
            . '<td>' . ((int)$u['id'] !== (int)$user['id']
                ? '<form method="post" action="index.php?r=admin_user_toggle">' . csrf_field()
                  . '<input type="hidden" name="id" value="' . (int)$u['id'] . '">'
                  . '<button class="btn small ghost">' . ((int)$u['is_active']===1?'Deactivate':'Activate') . '</button></form>' : '') . '</td></tr>';
    $body .= '</tbody></table></div><h2>Recent audit log</h2><div class="tablewrap"><table><thead><tr><th>When (UTC)</th><th>Actor</th><th>Action</th><th>Detail</th></tr></thead><tbody>';
    foreach ($audit as $a)
        $body .= '<tr><td>' . e($a['created_at']) . '</td><td>' . e($a['actor']) . '</td><td>' . e($a['action']) . '</td><td>' . e($a['detail']) . '</td></tr>';
    $body .= '</tbody></table></div>';
    layout($pdo,$user,'Admin',$body);
}

/* ---------------- Router ---------------- */
if ($method === 'POST') {
    switch ($route) {
        case 'login': do_login($pdo,$ip); break;
        case 'register': do_register($pdo,$ip); break;
        case 'logout':
            check_csrf(); $_SESSION = []; session_destroy(); header('Location: index.php'); exit;
        case 'profile_name':
            $user = require_login($user); check_csrf();
            $name = trim($_POST['name'] ?? '');
            if ($name === '') { flash('Name cannot be blank.','err'); redirect('profile'); }
            $pdo->prepare('UPDATE users SET name=? WHERE id=?')->execute([$name,(int)$user['id']]);
            flash('Name saved.'); redirect('profile');
        case 'profile_password':
            $user = require_login($user); check_csrf();
            $row = fetch_one($pdo,'SELECT password_hash FROM users WHERE id=?',[(int)$user['id']]);
            if (!password_verify($_POST['current_password'] ?? '', $row['password_hash'])
                || strlen($_POST['new_password'] ?? '') < 8) {
                flash('Current password is wrong, or the new password is under 8 characters.','err'); redirect('profile');
            }
            $pdo->prepare('UPDATE users SET password_hash=? WHERE id=?')
                ->execute([password_hash($_POST['new_password'],PASSWORD_DEFAULT),(int)$user['id']]);
            session_regenerate_id(true);
            audit($pdo,$user['email'],'password_change');
            flash('Password changed.'); redirect('profile');
        case 'project_save':
            $user = require_login($user);
            save_project($pdo,$user, isset($_POST['id']) && (int)$_POST['id']>0 ? (int)$_POST['id'] : null); break;
        case 'project_delete':
            $user = require_login($user); check_csrf();
            $p = require_project($pdo,$user,(int)($_POST['id'] ?? 0));
            $pdo->prepare('DELETE FROM projects WHERE id=?')->execute([(int)$p['id']]);
            audit($pdo,$user['email'],'project_delete',$p['name'] . ' (' . $p['domain'] . ')');
            flash('Project deleted.'); redirect('projects');
        case 'keyword_save':
            $user = require_login($user);
            save_keyword($pdo,$user, isset($_POST['id']) && (int)$_POST['id']>0 ? (int)$_POST['id'] : null); break;
        case 'keyword_delete':
            $user = require_login($user); check_csrf();
            $k = require_keyword($pdo,$user,(int)($_POST['id'] ?? 0));
            $pdo->prepare('DELETE FROM tracked_keywords WHERE id=?')->execute([(int)$k['id']]);
            flash('Keyword deleted.'); redirect('project',['id'=>(int)$k['project_id']]);
        case 'record_add':
            $user = require_login($user); check_csrf();
            $k = require_keyword($pdo,$user,(int)($_POST['keyword_id'] ?? 0));
            $pos = parse_position_input($_POST['position'] ?? '');
            if (!$pos['ok']) { flash('Position must be 1–100, or blank/NF for not found (never 0).','err'); redirect('keyword',['id'=>(int)$k['id']]); }
            try {
                $how = upsert_rank_record($pdo,(int)$k['id'],trim($_POST['checked_on'] ?? ''),$pos['position'],
                    trim($_POST['url_found'] ?? ''),'manual',trim($_POST['notes'] ?? ''),(int)$user['id']);
                $warn = trim($_POST['url_found'] ?? '') !== '' && !domain_matches(trim($_POST['url_found']), (string)$k['project_domain'])
                    ? ' Note: the URL found does not match the project domain — please verify.' : '';
                flash('Rank record ' . $how . ': ' . position_label($pos['position']) . ' on ' . trim($_POST['checked_on'] ?? '') . '.' . $warn);
            } catch (RankException $ex) { flash($ex->getMessage(),'err'); }
            redirect('keyword',['id'=>(int)$k['id']]);
        case 'record_delete':
            $user = require_login($user); check_csrf();
            $r = fetch_one($pdo,'SELECT r.*, k.project_id FROM rank_records r JOIN tracked_keywords k ON k.id=r.keyword_id WHERE r.id=?',
                [(int)($_POST['id'] ?? 0)]);
            if (!$r) { http_response_code(404); exit('Record not found.'); }
            require_keyword($pdo,$user,(int)$r['keyword_id']);
            $pdo->prepare('DELETE FROM rank_records WHERE id=?')->execute([(int)$r['id']]);
            flash('Rank record deleted.'); redirect('keyword',['id'=>(int)$r['keyword_id']]);
        case 'import':
            $user = require_login($user); do_import($pdo,$user); break;
        case 'competitor_add':
            $user = require_login($user); check_csrf();
            $p = require_project($pdo,$user,(int)($_POST['project_id'] ?? 0));
            $name = trim($_POST['name'] ?? ''); $domain = normalize_domain($_POST['domain'] ?? '');
            if ($name === '' || $domain === '') { flash('Enter a competitor name and a valid domain.','err'); redirect('competitors',['project_id'=>(int)$p['id']]); }
            try {
                $pdo->prepare('INSERT INTO competitors (project_id,name,domain,created_at) VALUES (?,?,?,?)')
                    ->execute([(int)$p['id'],$name,$domain,fmt_utc(now_utc())]);
                flash('Competitor added.');
            } catch (PDOException) { flash('That competitor domain is already tracked for this project.','err'); }
            redirect('competitors',['project_id'=>(int)$p['id']]);
        case 'competitor_delete':
            $user = require_login($user); check_csrf();
            $c = fetch_one($pdo,'SELECT * FROM competitors WHERE id=?',[(int)($_POST['id'] ?? 0)]);
            if (!$c) { http_response_code(404); exit('Competitor not found.'); }
            require_project($pdo,$user,(int)$c['project_id']);
            $pdo->prepare('DELETE FROM competitors WHERE id=?')->execute([(int)$c['id']]);
            flash('Competitor deleted.'); redirect('competitors',['project_id'=>(int)$c['project_id']]);
        case 'competitor_rank_add':
            $user = require_login($user); check_csrf();
            $p = require_project($pdo,$user,(int)($_POST['project_id'] ?? 0));
            $c = fetch_one($pdo,'SELECT * FROM competitors WHERE id=? AND project_id=?',
                [(int)($_POST['competitor_id'] ?? 0),(int)$p['id']]);
            $k = require_keyword($pdo,$user,(int)($_POST['keyword_id'] ?? 0));
            if (!$c || (int)$k['project_id'] !== (int)$p['id']) { flash('Competitor/keyword do not belong to this project.','err'); redirect('competitors',['project_id'=>(int)$p['id']]); }
            $pos = parse_position_input($_POST['position'] ?? '');
            $date = trim($_POST['checked_on'] ?? ''); $url = trim($_POST['url_found'] ?? '');
            if (!$pos['ok'] || !valid_date_str($date) || $date > today_str()
                || ($url !== '' && !preg_match('#^https?://#i',$url))) {
                flash('Enter a valid date (not future), position 1–100 or blank/NF, and an http(s) URL or none.','err');
                redirect('competitors',['project_id'=>(int)$p['id']]);
            }
            $existing = fetch_one($pdo,'SELECT id FROM competitor_ranks WHERE competitor_id=? AND keyword_id=? AND checked_on=?',
                [(int)$c['id'],(int)$k['id'],$date]);
            if ($existing)
                $pdo->prepare('UPDATE competitor_ranks SET position=?,url_found=?,source=? WHERE id=?')
                    ->execute([$pos['position'],$url,'manual',$existing['id']]);
            else
                $pdo->prepare('INSERT INTO competitor_ranks (competitor_id,keyword_id,checked_on,position,url_found,source,created_at) VALUES (?,?,?,?,?,?,?)')
                    ->execute([(int)$c['id'],(int)$k['id'],$date,$pos['position'],$url,'manual',fmt_utc(now_utc())]);
            $warn = $url !== '' && !domain_matches($url,(string)$c['domain'])
                ? ' Note: URL does not match the competitor domain — please verify.' : '';
            flash('Competitor rank saved: ' . position_label($pos['position']) . '.' . $warn);
            redirect('competitors',['project_id'=>(int)$p['id']]);
        case 'alert_rule_save':
            $user = require_login($user); check_csrf();
            $projectId = (int)($_POST['project_id'] ?? 0);
            if ($projectId) require_project($pdo,$user,$projectId);
            $threshold = max(1,min(100,(int)($_POST['threshold'] ?? 5)));
            $direction = in_array($_POST['direction'] ?? 'both',['both','gain','drop'],true) ? $_POST['direction'] : 'both';
            $existing = fetch_one($pdo,'SELECT id FROM alert_rules WHERE user_id=? AND project_id ' . ($projectId?'=?':'IS NULL'),
                $projectId ? [(int)$user['id'],$projectId] : [(int)$user['id']]);
            if ($existing)
                $pdo->prepare('UPDATE alert_rules SET threshold=?,direction=?,is_active=1 WHERE id=?')
                    ->execute([$threshold,$direction,$existing['id']]);
            else
                $pdo->prepare('INSERT INTO alert_rules (user_id,project_id,threshold,direction,created_at) VALUES (?,?,?,?,?)')
                    ->execute([(int)$user['id'],$projectId ?: null,$threshold,$direction,fmt_utc(now_utc())]);
            flash('Alert rule saved: ±' . $threshold . ' positions (' . $direction . ').');
            redirect('alerts', $projectId ? ['project_id'=>$projectId] : []);
        case 'queue_schedule':
            $user = require_login($user); check_csrf();
            $p = require_project($pdo,$user,(int)($_POST['project_id'] ?? 0));
            try {
                $n = enqueue_project_checks($pdo,$p,trim($_POST['scheduled_for'] ?? ''),$_POST['frequency'] ?? 'weekly');
                flash($n . ' check(s) queued. Without a connected SERP API they will become blocked_not_connected when due.');
            } catch (RankException $ex) { flash($ex->getMessage(),'err'); }
            redirect('queue');
        case 'queue_process':
            $user = require_login($user); check_csrf();
            $r = process_queue($pdo);
            audit($pdo,$user['email'],'queue_process',json_encode($r));
            flash('Due checks processed: ' . $r['blocked_not_connected'] . ' blocked_not_connected (no SERP API connected), '
                . $r['requeued'] . ' recurring check(s) re-queued. No ranks were fetched or invented.');
            redirect('queue');
        case 'queue_cancel':
            $user = require_login($user); check_csrf();
            $q = fetch_one($pdo,'SELECT q.*, k.project_id FROM check_queue q JOIN tracked_keywords k ON k.id=q.keyword_id WHERE q.id=?',
                [(int)($_POST['id'] ?? 0)]);
            if (!$q) { http_response_code(404); exit('Queue entry not found.'); }
            require_project($pdo,$user,(int)$q['project_id']);
            $pdo->prepare("UPDATE check_queue SET status='cancelled',updated_at=? WHERE id=? AND status='queued'")
                ->execute([fmt_utc(now_utc()),(int)$q['id']]);
            flash('Queued check cancelled.'); redirect('queue');
        case 'admin_settings':
            $user = require_admin($user); check_csrf();
            $tz = trim($_POST['timezone'] ?? 'Asia/Kolkata');
            if (!valid_tz($tz) || trim($_POST['app_name'] ?? '') === '') { flash('Enter an app name and a valid timezone.','err'); redirect('admin'); }
            set_setting($pdo,'app_name',trim($_POST['app_name']));
            set_setting($pdo,'timezone',$tz);
            set_setting($pdo,'currency',strtoupper(trim($_POST['currency'] ?? 'INR')) ?: 'INR');
            set_setting($pdo,'contact_email',trim($_POST['contact_email'] ?? ''));
            set_setting($pdo,'default_alert_threshold',(string)max(1,min(100,(int)($_POST['default_alert_threshold'] ?? 5))));
            audit($pdo,$user['email'],'admin_settings');
            flash('Settings saved.'); redirect('admin');
        case 'admin_user_toggle':
            $user = require_admin($user); check_csrf();
            $target = fetch_one($pdo,'SELECT id,is_active,email FROM users WHERE id=?',[(int)($_POST['id'] ?? 0)]);
            if ($target && (int)$target['id'] !== (int)$user['id']) {
                $pdo->prepare('UPDATE users SET is_active=? WHERE id=?')
                    ->execute([(int)$target['is_active']===1?0:1,(int)$target['id']]);
                audit($pdo,$user['email'],'admin_user_toggle',$target['email']);
                flash('User updated.');
            }
            redirect('admin');
        default:
            http_response_code(404); exit('Unknown action.');
    }
}

switch ($route) {
    case 'home': page_home($pdo,$user); break;
    case 'pricing': case 'faq': case 'privacy': case 'terms': case 'contact':
        page_static($pdo,$user,$route); break;
    case 'login': page_login($pdo,$user); break;
    case 'register': page_register($pdo,$user); break;
    case 'profile': page_profile($pdo,require_login($user)); break;
    case 'dashboard': page_dashboard($pdo,require_login($user)); break;
    case 'projects': page_projects($pdo,require_login($user)); break;
    case 'project_new':
        $user = require_login($user);
        layout($pdo,$user,'New project','<h1>New project</h1>' . project_form([],'index.php?r=project_save'));
        break;
    case 'project_edit':
        $user = require_login($user);
        $p = require_project($pdo,$user,(int)($_GET['id'] ?? 0));
        layout($pdo,$user,'Edit project','<h1>Edit project</h1>'
            . str_replace('</form>','<input type="hidden" name="id" value="' . (int)$p['id'] . '"></form>',
                project_form($p,'index.php?r=project_save')));
        break;
    case 'project': page_project($pdo,require_login($user)); break;
    case 'keywords': page_keywords($pdo,require_login($user)); break;
    case 'keyword_new':
        $user = require_login($user);
        $p = require_project($pdo,$user,(int)($_GET['project_id'] ?? 0));
        layout($pdo,$user,'Add keyword','<h1>Add keyword — ' . e($p['name']) . '</h1>'
            . keyword_form([],$p,'index.php?r=keyword_save'));
        break;
    case 'keyword_edit':
        $user = require_login($user);
        $k = require_keyword($pdo,$user,(int)($_GET['id'] ?? 0));
        $p = require_project($pdo,$user,(int)$k['project_id']);
        layout($pdo,$user,'Edit keyword','<h1>Edit keyword</h1>'
            . str_replace('</form>','<input type="hidden" name="id" value="' . (int)$k['id'] . '"></form>',
                keyword_form($k,$p,'index.php?r=keyword_save')));
        break;
    case 'keyword': page_keyword($pdo,require_login($user)); break;
    case 'import': page_import($pdo,require_login($user)); break;
    case 'export': do_export($pdo,require_login($user)); break;
    case 'competitors': page_competitors($pdo,require_login($user)); break;
    case 'alerts': page_alerts($pdo,require_login($user)); break;
    case 'queue': page_queue($pdo,require_login($user)); break;
    case 'integrations': page_integrations($pdo,require_login($user)); break;
    case 'admin': page_admin($pdo,require_login($user)); break;
    default:
        http_response_code(404);
        layout($pdo,$user,'Not found','<h1>404 — page not found</h1><p><a href="index.php">Go home</a></p>');
}
