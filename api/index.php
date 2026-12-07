<?php
// -----------------------------------------------------------------------------
// Content-calendar API — PHP + SQLite, for cPanel hosting.
// Single front controller: api/.htaccess routes every /api/* request here.
//
// SQLite means NO database server, user, or password — the data lives in a file
// (api/data/calendar.sqlite) on your cPanel disk. The file + tables are created
// automatically on first run.
//
// Multi-tenant + access control:
//   • Apar TEAM users (individual logins) can switch between every client
//     workspace and edit everything. They can also see/edit client passwords.
//   • CLIENT users have ONE workspace each and can only view + review (approve /
//     request changes / comment) — they cannot edit content.
// Each client = an isolated workspace; every data row is scoped by client_id.
//
// Photos/videos are stored as files on disk (default public_html-side media/)
// and served directly by Apache at /media/<file>.
// -----------------------------------------------------------------------------
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');

// ── Config (optional — media + CORS + first-run setup secrets) ──
$CONFIG = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
if (!is_array($CONFIG)) {
    $CONFIG = [];
}
$MEDIA_DIR    = rtrim((string) ($CONFIG['media_dir'] ?? (__DIR__ . '/../media')), '/');
$MEDIA_URL    = rtrim((string) ($CONFIG['media_url'] ?? '/media'), '/');
$ALLOW_ORIGIN = (string) ($CONFIG['allow_origin'] ?? '*');
// Where the SQLite database file lives (kept out of the web root by data/.htaccess).
$DB_FILE = (string) ($CONFIG['db_file'] ?? (__DIR__ . '/data/calendar.sqlite'));
// Secret used to reversibly encrypt client passwords so the team can view them.
$SECRET_KEY = (string) ($CONFIG['secret_key'] ?? '');
// How long a login stays valid (sliding — refreshed on each request).
$SESSION_TTL_DAYS = (int) ($CONFIG['session_ttl_days'] ?? 14);

// ── Helpers ──
function send_json($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
function no_content(): void
{
    http_response_code(204);
    exit;
}
function fail(string $message, int $code = 400): void
{
    send_json(['error' => $message], $code);
}
function body_json(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}
function new_id(): string
{
    return bin2hex(random_bytes(12));
}
function new_token(): string
{
    return bin2hex(random_bytes(32));
}
function now_iso(): string
{
    $t = microtime(true);
    $ms = (int) floor(($t - floor($t)) * 1000);
    return gmdate('Y-m-d\TH:i:s', (int) $t) . sprintf('.%03dZ', $ms);
}
function iso_plus_days(int $days): string
{
    return gmdate('Y-m-d\TH:i:s', time() + $days * 86400) . '.000Z';
}

// ── Reversible secret (client passwords) ─────────────────────────────────────
// Team must be able to READ a client's password, so it can't be one-way hashed.
// We encrypt it with AES-256-CBC using the config secret_key. If the host lacks
// openssl, we transparently fall back to a plaintext store (still inside the
// non-web-reachable SQLite file). Stored values are self-describing via a prefix.
function enc_secret(string $plain): string
{
    global $SECRET_KEY;
    if ($SECRET_KEY !== '') {
        // A key is configured → we MUST encrypt. Never silently downgrade to a
        // plaintext store (that would write the client's real password in the
        // clear despite the operator asking for encryption). Fail closed instead.
        if (!function_exists('openssl_encrypt')) {
            error_log('enc_secret: secret_key set but openssl extension unavailable');
            throw new RuntimeException('Encryption unavailable on this server');
        }
        $key = hash('sha256', $SECRET_KEY, true);
        $iv  = random_bytes(16);
        $ct  = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($ct === false) {
            error_log('enc_secret: openssl_encrypt failed');
            throw new RuntimeException('Encryption failed');
        }
        return 'enc:' . base64_encode($iv . $ct);
    }
    // No key configured → documented plaintext fallback (DB is non-web-reachable).
    return 'plain:' . $plain;
}
/** Decrypt a stored secret. Returns null when an 'enc:' value can't be decrypted
 *  (lost/changed secret_key, missing openssl) so callers can tell that apart from
 *  a genuinely empty password. */
function dec_secret(string $stored): ?string
{
    global $SECRET_KEY;
    if (strncmp($stored, 'enc:', 4) === 0) {
        if (!function_exists('openssl_decrypt') || $SECRET_KEY === '') {
            return null;
        }
        $key = hash('sha256', $SECRET_KEY, true);
        $raw = base64_decode(substr($stored, 4), true);
        if ($raw === false || strlen($raw) < 17) {
            return null;
        }
        $iv  = substr($raw, 0, 16);
        $out = openssl_decrypt(substr($raw, 16), 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
        return $out === false ? null : $out;
    }
    if (strncmp($stored, 'plain:', 6) === 0) {
        return substr($stored, 6);
    }
    return $stored; // legacy / unprefixed
}

/** Validate a CSS hex colour (#rgb … #rrggbbaa); returns null if not one. */
function clean_hex($v): ?string
{
    $v = is_string($v) ? trim($v) : '';
    return preg_match('/^#[0-9a-fA-F]{3,8}$/', $v) ? $v : null;
}

/** Serialize a client row (optionally with its decrypted password). */
function hydrate_client(array $r, bool $withPassword = false): array
{
    $out = [
        'id'          => $r['id'],
        'name'        => $r['name'],
        'username'    => $r['username'],
        'status'      => $r['status'],
        'brand_color' => $r['brand_color'] ?? null,
        'text_color'  => $r['text_color'] ?? null,
        'bg_color'    => $r['bg_color'] ?? null,
        'calendar_sectioning' => (bool) ($r['calendar_sectioning'] ?? false),
        'created_at'  => $r['created_at'] ?? null,
        'updated_at'  => $r['updated_at'] ?? null,
    ];
    if ($withPassword) {
        $out['password'] = dec_secret($r['password_enc']);
    }
    return $out;
}

// ── Schema ───────────────────────────────────────────────────────────────────
function ensure_column(PDO $db, string $table, string $col, string $ddl): void
{
    $cols = $db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array($col, $cols, true)) {
        $db->exec("ALTER TABLE $table ADD COLUMN $ddl");
    }
}

function init_schema(PDO $db): void
{
    $db->exec(<<<SQL
CREATE TABLE IF NOT EXISTS content_items (
  id TEXT PRIMARY KEY,
  date TEXT NOT NULL,
  day_of_week TEXT,
  type TEXT NOT NULL,
  post_format TEXT,
  media_type TEXT,
  media TEXT,
  title TEXT,
  caption TEXT,
  drive_link TEXT,
  category_id TEXT,
  status TEXT NOT NULL DEFAULT 'idea',
  assigned_to TEXT,
  notes TEXT,
  grid_position INTEGER,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS categories (
  id TEXT PRIMARY KEY, name TEXT NOT NULL, color TEXT NOT NULL, created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS special_days (
  id TEXT PRIMARY KEY, date TEXT NOT NULL, label TEXT NOT NULL, color TEXT NOT NULL, created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_sd_date ON special_days(date);
CREATE TABLE IF NOT EXISTS period_locks (
  id TEXT PRIMARY KEY, scope TEXT NOT NULL, start_date TEXT NOT NULL, end_date TEXT NOT NULL,
  finalized_by TEXT, finalized_at TEXT NOT NULL, note TEXT
);
-- day_notes: NEW shape (surrogate id + per-client uniqueness). On databases that
-- still have the OLD shape (PRIMARY KEY date), the rebuild in bootstrap converts it.
CREATE TABLE IF NOT EXISTS day_notes (
  id TEXT PRIMARY KEY, client_id TEXT NOT NULL, date TEXT NOT NULL, note TEXT NOT NULL,
  drive_link TEXT, updated_by TEXT, updated_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS team_members (
  id TEXT PRIMARY KEY, name TEXT NOT NULL, created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS app_info (
  id TEXT PRIMARY KEY, content TEXT NOT NULL, updated_at TEXT NOT NULL
);

-- ── Access control + multi-tenancy ──
CREATE TABLE IF NOT EXISTS clients (
  id TEXT PRIMARY KEY, name TEXT NOT NULL, username TEXT NOT NULL UNIQUE,
  password_enc TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'active',
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS team_users (
  id TEXT PRIMARY KEY, name TEXT NOT NULL, username TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'active',
  created_at TEXT NOT NULL, updated_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS sessions (
  token TEXT PRIMARY KEY, user_kind TEXT NOT NULL, user_id TEXT NOT NULL,
  client_id TEXT, created_at TEXT NOT NULL, expires_at TEXT NOT NULL, last_seen TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_sessions_expires ON sessions(expires_at);
CREATE TABLE IF NOT EXISTS content_comments (
  id TEXT PRIMARY KEY, client_id TEXT NOT NULL, content_id TEXT NOT NULL,
  author_kind TEXT NOT NULL, author_id TEXT NOT NULL, author_name TEXT,
  body TEXT NOT NULL, created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_comments_item ON content_comments(client_id, content_id);
SQL);

    // Legacy migration: pre-existing day_notes may lack drive_link.
    $dnCols = $db->query("PRAGMA table_info(day_notes)")->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('drive_link', $dnCols, true)) {
        $db->exec("ALTER TABLE day_notes ADD COLUMN drive_link TEXT");
    }

    // Scope every data table by client_id (added nullable; back-filled in bootstrap).
    foreach (['content_items', 'categories', 'special_days', 'period_locks', 'team_members', 'app_info'] as $t) {
        ensure_column($db, $t, 'client_id', 'client_id TEXT');
        $db->exec("CREATE INDEX IF NOT EXISTS idx_{$t}_client ON $t(client_id)");
    }
    // Per-item client review state (1:1 with the item).
    ensure_column($db, 'content_items', 'approval_state', "approval_state TEXT NOT NULL DEFAULT 'pending'");
    ensure_column($db, 'content_items', 'approval_updated_at', 'approval_updated_at TEXT');
    ensure_column($db, 'content_items', 'approval_updated_by', 'approval_updated_by TEXT');

    // Festive tagging: mark an item as festival content + the festival's name.
    ensure_column($db, 'content_items', 'is_festive', 'is_festive INTEGER NOT NULL DEFAULT 0');
    ensure_column($db, 'content_items', 'festival_name', 'festival_name TEXT');
    // A single ordered list keeps a primary and optional second section atomic.
    ensure_column($db, 'content_items', 'calendar_sections', 'calendar_sections TEXT');

    // Per-client brand theme (drives the whole app's colours for that workspace).
    ensure_column($db, 'clients', 'brand_color', 'brand_color TEXT');
    ensure_column($db, 'clients', 'text_color', 'text_color TEXT');
    ensure_column($db, 'clients', 'bg_color', 'bg_color TEXT');
    ensure_column($db, 'clients', 'calendar_sectioning', 'calendar_sectioning INTEGER NOT NULL DEFAULT 0');

    // Per-day client notes / suggestions thread (client posts; team replies + acks).
    $db->exec(
        "CREATE TABLE IF NOT EXISTS day_comments (
           id TEXT PRIMARY KEY, client_id TEXT NOT NULL, date TEXT NOT NULL,
           author_kind TEXT NOT NULL, author_id TEXT, author_name TEXT, body TEXT NOT NULL,
           acknowledged INTEGER NOT NULL DEFAULT 0, acknowledged_by TEXT, created_at TEXT NOT NULL
         )"
    );
    $db->exec("CREATE INDEX IF NOT EXISTS idx_day_comments ON day_comments(client_id, date)");

    // Indexes are created AFTER the column guards, each tolerant of legacy drift —
    // a single missing/renamed column must never throw on every request and brick
    // the API.
    foreach (['idx_ci_date' => 'date', 'idx_ci_type' => 'type', 'idx_ci_grid' => 'grid_position'] as $idx => $col) {
        try {
            $db->exec("CREATE INDEX IF NOT EXISTS $idx ON content_items($col)");
        } catch (Throwable $e) {
            error_log("init_schema: skipped index $idx ($col): " . $e->getMessage());
        }
    }
}

// First-run setup: create the first admin, seed a client from any existing data,
// back-fill client_id, and rebuild day_notes if it's still in the old shape.
// Idempotent: a no-op once any team user exists.
function bootstrap_if_needed(PDO $db, array $CONFIG): void
{
    $hasTeam = (bool) $db->query("SELECT 1 FROM team_users LIMIT 1")->fetchColumn();
    if ($hasTeam) {
        return; // already set up
    }
    $adminUser = trim((string) ($CONFIG['admin_username'] ?? 'admin'));
    $adminPass = (string) ($CONFIG['admin_password'] ?? '');
    if ($adminPass === '') {
        // Not configured yet. Don't fail the whole API — login will report this.
        return;
    }

    $now = now_iso();
    try {
        // Serialize concurrent first-requests: take the write lock up front
        // (busy_timeout makes a second writer wait here), then re-check under the
        // lock so only one request actually seeds — the loser becomes a no-op
        // instead of hitting a UNIQUE violation.
        $db->exec('BEGIN IMMEDIATE');
        if ($db->query("SELECT 1 FROM team_users LIMIT 1")->fetchColumn()) {
            $db->exec('COMMIT');
            return;
        }

        // 1. First Apar admin (password one-way hashed).
        $db->prepare(
            "INSERT INTO team_users (id, name, username, password_hash, status, created_at, updated_at)
             VALUES (?,?,?,?, 'active', ?, ?)"
        )->execute([new_id(), 'Apar Admin', $adminUser, password_hash($adminPass, PASSWORD_DEFAULT), $now, $now]);

        // 2. Seed client #1 — adopts all pre-existing calendar data.
        $seedId   = new_id();
        $seedName = (string) ($CONFIG['seed_client_name'] ?? 'Chheda Jewellers');
        $seedUser = (string) ($CONFIG['seed_client_username'] ?? 'chhedas');
        $seedPass = (string) ($CONFIG['seed_client_password'] ?? bin2hex(random_bytes(6)));
        $db->prepare(
            "INSERT INTO clients (id, name, username, password_enc, status, created_at, updated_at)
             VALUES (?,?,?,?, 'active', ?, ?)"
        )->execute([$seedId, $seedName, $seedUser, enc_secret($seedPass), $now, $now]);

        // 3. Back-fill client_id on legacy rows.
        foreach (['content_items', 'categories', 'special_days', 'period_locks', 'team_members', 'app_info'] as $t) {
            $db->prepare("UPDATE $t SET client_id = ? WHERE client_id IS NULL")->execute([$seedId]);
        }

        // 4. day_notes: convert OLD shape (PK date, no client_id) → new shape.
        $dn = $db->query("PRAGMA table_info(day_notes)")->fetchAll(PDO::FETCH_ASSOC);
        $hasClient = false;
        $datePk = false;
        foreach ($dn as $c) {
            if ($c['name'] === 'client_id') $hasClient = true;
            if ($c['name'] === 'date' && (int) $c['pk'] === 1) $datePk = true;
        }
        if ($dn && !$hasClient && $datePk) {
            // Drop any orphaned scratch table left by a previously aborted run so
            // the rename target is free (the orphan is never-committed; no data).
            $db->exec("DROP TABLE IF EXISTS day_notes_old");
            $db->exec("ALTER TABLE day_notes RENAME TO day_notes_old");
            $db->exec(
                "CREATE TABLE day_notes (
                   id TEXT PRIMARY KEY, client_id TEXT NOT NULL, date TEXT NOT NULL, note TEXT NOT NULL,
                   drive_link TEXT, updated_by TEXT, updated_at TEXT NOT NULL
                 )"
            );
            $db->prepare(
                "INSERT INTO day_notes (id, client_id, date, note, drive_link, updated_by, updated_at)
                 SELECT lower(hex(randomblob(12))), ?, date, note, drive_link, updated_by, updated_at
                 FROM day_notes_old"
            )->execute([$seedId]);
            $db->exec("DROP TABLE day_notes_old");
        }
        // Per-client uniqueness for day notes.
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_day_notes_client_date ON day_notes(client_id, date)");

        $db->exec('COMMIT');
    } catch (Throwable $e) {
        try {
            $db->exec('ROLLBACK');
        } catch (Throwable $ignored) {
            /* no active transaction */
        }
        error_log('First-run setup failed: ' . $e->getMessage());
        fail('Server setup error', 500);
    }
}

function pdo(): PDO
{
    global $DB_FILE, $CONFIG;
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dir = dirname($DB_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    // Keep the database file (and its -wal/-shm) unreachable from the web.
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents(
            $ht,
            "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n" .
            "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n"
        );
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        fail('Data folder is not writable: ' . $dir . ' (chmod it to 755)', 500);
    }
    try {
        $pdo = new PDO('sqlite:' . $DB_FILE, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        init_schema($pdo);
        bootstrap_if_needed($pdo, $CONFIG);
    } catch (Throwable $e) {
        error_log('Database error: ' . $e->getMessage());
        fail('Database unavailable', 500);
    }
    return $pdo;
}

// ── CORS ──
if ($ALLOW_ORIGIN !== '') {
    header('Access-Control-Allow-Origin: ' . ($ALLOW_ORIGIN === '*' ? '*' : $ALLOW_ORIGIN));
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Client-Id');
    header('Access-Control-Max-Age: 86400');
}
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    no_content();
}

// ── Route parsing: strip the /api base, split into segments ──
$scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/api/index.php')), '/');
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
if ($scriptDir !== '' && strpos($uriPath, $scriptDir) === 0) {
    $uriPath = substr($uriPath, strlen($scriptDir));
}
$seg = array_values(array_filter(explode('/', $uriPath), fn($s) => $s !== ''));
$seg = array_map('rawurldecode', $seg);
if (isset($seg[0]) && $seg[0] === 'api') {
    array_shift($seg);
}
$n = count($seg);
$r0 = $seg[0] ?? '';

// ═══════════════════════ AUTH CONTEXT ═══════════════════════
function bearer_token(): ?string
{
    // Apache/cPanel often strips Authorization; api/.htaccess re-exposes it as
    // REDIRECT_HTTP_AUTHORIZATION (see DEPLOY-CPANEL.md).
    $h = $_SERVER['HTTP_AUTHORIZATION']
        ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? (function_exists('apache_request_headers')
            ? (apache_request_headers()['Authorization'] ?? '') : ''));
    if (is_string($h) && preg_match('/Bearer\s+(\S+)/i', $h, $m)) {
        return $m[1];
    }
    return null;
}

/** Resolve the current session → ['kind','user_id','client_id','name'] or null. */
function current_context(): ?array
{
    global $SESSION_TTL_DAYS;
    $tok = bearer_token();
    if (!$tok) {
        return null;
    }
    $db = pdo();
    $st = $db->prepare("SELECT * FROM sessions WHERE token = ?");
    $st->execute([$tok]);
    $s = $st->fetch();
    if (!$s || strcmp((string) $s['expires_at'], now_iso()) < 0) {
        return null; // missing or expired
    }

    if ($s['user_kind'] === 'client') {
        // Client sessions are bound to one workspace; the X-Client-Id header is ignored.
        $cl = $db->prepare("SELECT name, status FROM clients WHERE id = ?");
        $cl->execute([$s['client_id']]);
        $crow = $cl->fetch();
        if (!$crow || $crow['status'] !== 'active') {
            return null; // workspace disabled/deleted → session invalid
        }
        $clientId = $s['client_id'];
        $name = (string) $crow['name'];
    } else {
        // Team: name from team_users; active workspace from a validated header.
        $tu = $db->prepare("SELECT name, status FROM team_users WHERE id = ?");
        $tu->execute([$s['user_id']]);
        $trow = $tu->fetch();
        if (!$trow || $trow['status'] !== 'active') {
            return null;
        }
        $name = (string) $trow['name'];
        $hdr = (string) ($_SERVER['HTTP_X_CLIENT_ID'] ?? '');
        $clientId = null;
        if ($hdr !== '') {
            $c = $db->prepare("SELECT 1 FROM clients WHERE id = ? AND status = 'active'");
            $c->execute([$hdr]);
            if ($c->fetchColumn()) {
                $clientId = $hdr;
            }
        }
    }

    // Sliding refresh.
    $db->prepare("UPDATE sessions SET expires_at = ?, last_seen = ? WHERE token = ?")
       ->execute([iso_plus_days($SESSION_TTL_DAYS), now_iso(), $tok]);

    return ['kind' => $s['user_kind'], 'user_id' => $s['user_id'], 'client_id' => $clientId, 'name' => $name];
}

function require_auth(): array
{
    $ctx = current_context();
    if (!$ctx) {
        fail('Unauthorized', 401);
    }
    return $ctx;
}
function require_team(array $ctx): void
{
    if ($ctx['kind'] !== 'team') {
        fail('Forbidden — team access required', 403);
    }
}
function require_client_scope(array $ctx): string
{
    if (empty($ctx['client_id'])) {
        fail('No active client workspace (X-Client-Id required)', 400);
    }
    return (string) $ctx['client_id'];
}

$db = pdo();
require_once __DIR__ . '/tracker.php';
tracker_schema($db);
if ($r0 === 'tracker') tracker_routes($db, $seg, $method);

// ═══════════════════════════ HEALTH ═══════════════════════════ (public)
if ($r0 === 'health') {
    send_json([
        'ok'      => true,
        'time'    => now_iso(),
        'engine'  => 'sqlite',
        'crypto'  => function_exists('openssl_encrypt') ? 'openssl' : 'plaintext',
        'hasAdmin' => (bool) $db->query("SELECT 1 FROM team_users LIMIT 1")->fetchColumn(),
        // The EFFECTIVE upload limits, so "why did my upload fail?" can be
        // answered from a browser instead of a cPanel login. `.htaccess`
        // php_value only applies under mod_php and api/.user.ini only under
        // PHP-FPM/CGI — this reports whichever actually won.
        'php'     => PHP_VERSION,
        'sapi'    => PHP_SAPI,
        // gd drives the grid-tile thumbnails; without it the grid falls back to
        // full-size masters and gets slow on phones.
        'thumbnails' => extension_loaded('gd') ? 'gd' : 'unavailable',
        'limits'  => [
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size'       => ini_get('post_max_size'),
            'memory_limit'        => ini_get('memory_limit'),
            'max_execution_time'  => ini_get('max_execution_time'),
        ],
    ]);
}

// ═══════════════════════════ AUTH ═══════════════════════════
if ($r0 === 'auth') {
    if ($method === 'POST' && $n === 2 && $seg[1] === 'login') {
        $b = body_json();
        $username = trim((string) ($b['username'] ?? ''));
        $password = (string) ($b['password'] ?? '');
        // Opportunistic cleanup of expired sessions.
        $db->prepare("DELETE FROM sessions WHERE expires_at < ?")->execute([now_iso()]);

        if ($username === '' || $password === '') {
            fail('Username and password are required', 400);
        }
        $now = now_iso();

        // 1) Team user (hashed password).
        $tu = $db->prepare("SELECT * FROM team_users WHERE username = ? AND status = 'active'");
        $tu->execute([$username]);
        $team = $tu->fetch();
        if ($team && password_verify($password, $team['password_hash'])) {
            $token = new_token();
            $db->prepare(
                "INSERT INTO sessions (token, user_kind, user_id, client_id, created_at, expires_at, last_seen)
                 VALUES (?, 'team', ?, NULL, ?, ?, ?)"
            )->execute([$token, $team['id'], $now, iso_plus_days($GLOBALS['SESSION_TTL_DAYS']), $now]);
            send_json(['token' => $token, 'kind' => 'team', 'name' => $team['name'], 'user_id' => $team['id']]);
        }

        // 2) Client user (reversible password). dec_secret() returns null if the
        // stored value can't be decrypted (lost secret_key) — never authenticate.
        $cl = $db->prepare("SELECT * FROM clients WHERE username = ? AND status = 'active'");
        $cl->execute([$username]);
        $client = $cl->fetch();
        if ($client) {
            $dec = dec_secret($client['password_enc']);
            if ($dec !== null && hash_equals($dec, $password)) {
                $token = new_token();
                $db->prepare(
                    "INSERT INTO sessions (token, user_kind, user_id, client_id, created_at, expires_at, last_seen)
                     VALUES (?, 'client', ?, ?, ?, ?, ?)"
                )->execute([$token, $client['id'], $client['id'], $now, iso_plus_days($GLOBALS['SESSION_TTL_DAYS']), $now]);
                send_json([
                    'token' => $token, 'kind' => 'client', 'name' => $client['name'],
                    'user_id' => $client['id'], 'client_id' => $client['id'],
                ]);
            }
        }

        // Uniform effort + error to avoid username enumeration. The dummy hash is
        // generated at the SAME cost as real hashes, so login timing can't reveal
        // which usernames are real (esp. privileged team) accounts.
        if (!$team) {
            static $dummyHash = null;
            if ($dummyHash === null) {
                $dummyHash = password_hash('invalid-account', PASSWORD_DEFAULT);
            }
            password_verify($password, $dummyHash);
        }
        fail('Invalid username or password', 401);
    }

    $ctx = require_auth();

    if ($method === 'POST' && $n === 2 && $seg[1] === 'logout') {
        $tok = bearer_token();
        if ($tok) {
            $db->prepare("DELETE FROM sessions WHERE token = ?")->execute([$tok]);
        }
        no_content();
    }

    if ($method === 'GET' && $n === 2 && $seg[1] === 'me') {
        if ($ctx['kind'] === 'team') {
            $clients = $db->query(
                "SELECT id, name, username, status, brand_color, text_color, bg_color, calendar_sectioning FROM clients ORDER BY name ASC"
            )->fetchAll();
            foreach ($clients as &$client) $client['calendar_sectioning'] = (bool) $client['calendar_sectioning'];
            unset($client);
            send_json([
                'kind'             => 'team',
                'name'             => $ctx['name'],
                'user_id'          => $ctx['user_id'],
                'active_client_id' => $ctx['client_id'],
                'clients'          => $clients,
            ]);
        }
        // Client: just their own workspace.
        $cl = $db->prepare("SELECT id, name, username, status, brand_color, text_color, bg_color, calendar_sectioning FROM clients WHERE id = ?");
        $cl->execute([$ctx['client_id']]);
        $self = $cl->fetch();
        if ($self) $self['calendar_sectioning'] = (bool) $self['calendar_sectioning'];
        send_json([
            'kind'             => 'client',
            'name'             => $ctx['name'],
            'user_id'          => $ctx['user_id'],
            'active_client_id' => $ctx['client_id'],
            'clients'          => $self ? [$self] : [],
        ]);
    }
    fail('Not found', 404);
}

// ═══════════════════════════ CLIENTS (team only) ═══════════════════════════
if ($r0 === 'clients') {
    $ctx = require_auth();
    require_team($ctx);

    if ($method === 'GET' && $n === 1) {
        $rows = $db->query("SELECT * FROM clients ORDER BY name ASC")->fetchAll();
        send_json(array_map(fn($r) => hydrate_client($r, true), $rows));
    }

    if ($method === 'POST' && $n === 1) {
        $b = body_json();
        $name = trim((string) ($b['name'] ?? ''));
        $username = trim((string) ($b['username'] ?? ''));
        $password = (string) ($b['password'] ?? '');
        if ($name === '' || $username === '' || $password === '') {
            fail('name, username and password are required');
        }
        $dup = $db->prepare("SELECT 1 FROM clients WHERE username = ?");
        $dup->execute([$username]);
        if ($dup->fetchColumn()) {
            fail('That username is already taken', 409);
        }
        $id = new_id();
        $now = now_iso();
        $db->prepare(
            "INSERT INTO clients (id, name, username, password_enc, status, brand_color, text_color, bg_color, calendar_sectioning, created_at, updated_at)
             VALUES (?,?,?,?, 'active', ?, ?, ?, ?, ?, ?)"
        )->execute([
            $id, $name, $username, enc_secret($password),
            clean_hex($b['brand_color'] ?? null), clean_hex($b['text_color'] ?? null), clean_hex($b['bg_color'] ?? null),
            ($b['calendar_sectioning'] ?? false) === true ? 1 : 0,
            $now, $now,
        ]);
        $st = $db->prepare("SELECT * FROM clients WHERE id = ?");
        $st->execute([$id]);
        send_json(hydrate_client($st->fetch(), true), 201);
    }

    if ($n === 2) {
        $id = $seg[1];
        if ($method === 'GET') {
            $st = $db->prepare("SELECT * FROM clients WHERE id = ?");
            $st->execute([$id]);
            $r = $st->fetch();
            if (!$r) fail('Not found', 404);
            send_json(hydrate_client($r, true));
        }
        if ($method === 'PATCH') {
            $b = body_json();
            $sets = [];
            $vals = [];
            if (array_key_exists('name', $b)) {
                $sets[] = 'name = ?';
                $vals[] = trim((string) $b['name']);
            }
            if (array_key_exists('username', $b)) {
                $u = trim((string) $b['username']);
                $dup = $db->prepare("SELECT 1 FROM clients WHERE username = ? AND id <> ?");
                $dup->execute([$u, $id]);
                if ($dup->fetchColumn()) {
                    fail('That username is already taken', 409);
                }
                $sets[] = 'username = ?';
                $vals[] = $u;
            }
            $pwChanged = false;
            if (array_key_exists('password', $b) && (string) $b['password'] !== '') {
                $sets[] = 'password_enc = ?';
                $vals[] = enc_secret((string) $b['password']);
                $pwChanged = true;
            }
            if (array_key_exists('status', $b)) {
                $status = $b['status'] === 'disabled' ? 'disabled' : 'active';
                $sets[] = 'status = ?';
                $vals[] = $status;
                // Disabling a client kills its live sessions.
                if ($status === 'disabled') {
                    $db->prepare("DELETE FROM sessions WHERE user_kind = 'client' AND client_id = ?")->execute([$id]);
                }
            }
            foreach (['brand_color', 'text_color', 'bg_color'] as $col) {
                if (array_key_exists($col, $b)) {
                    $sets[] = "$col = ?";
                    $vals[] = clean_hex($b[$col]); // null clears it
                }
            }
            if (array_key_exists('calendar_sectioning', $b)) {
                $sets[] = 'calendar_sectioning = ?';
                $vals[] = $b['calendar_sectioning'] === true ? 1 : 0;
            }
            if (!$sets) {
                fail('Nothing to update');
            }
            $sets[] = 'updated_at = ?';
            $vals[] = now_iso();
            $vals[] = $id;
            $db->prepare("UPDATE clients SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
            // Rotating a client's password revokes that client's live sessions, so a
            // reset truly cuts off access (the team caller holds a separate session).
            if ($pwChanged) {
                $db->prepare("DELETE FROM sessions WHERE user_kind = 'client' AND client_id = ?")->execute([$id]);
            }
            $st = $db->prepare("SELECT * FROM clients WHERE id = ?");
            $st->execute([$id]);
            $r = $st->fetch();
            if (!$r) fail('Not found', 404);
            send_json(hydrate_client($r, true));
        }
        if ($method === 'DELETE') {
            // Gather media paths BEFORE deleting rows.
            $mrows = $db->prepare("SELECT media FROM content_items WHERE client_id = ?");
            $mrows->execute([$id]);
            $paths = [];
            foreach ($mrows->fetchAll(PDO::FETCH_COLUMN, 0) as $mediaJson) {
                $arr = json_decode((string) $mediaJson, true) ?: [];
                foreach ($arr as $m) {
                    if (is_string($m)) {
                        $paths[] = $m;
                    } elseif (is_array($m) && isset($m['path'])) {
                        $paths[] = $m['path'];
                    }
                }
            }
            $db->beginTransaction();
            foreach (['content_items', 'categories', 'special_days', 'period_locks',
                      'team_members', 'app_info', 'content_comments', 'day_notes', 'day_comments', 'tracker_records', 'tracker_uploads'] as $t) {
                $db->prepare("DELETE FROM $t WHERE client_id = ?")->execute([$id]);
            }
            $db->prepare("DELETE FROM sessions WHERE user_kind = 'client' AND client_id = ?")->execute([$id]);
            $db->prepare("DELETE FROM clients WHERE id = ?")->execute([$id]);
            $db->commit();
            // Disk cleanup AFTER commit (can't roll back unlinks).
            delete_media_files($paths);
            no_content();
        }
    }
    fail('Not found', 404);
}

// ═══════════════════════════ TEAM USERS (team only) ═══════════════════════════
if ($r0 === 'team-users') {
    $ctx = require_auth();
    require_team($ctx);

    if ($method === 'GET' && $n === 1) {
        $rows = $db->query(
            "SELECT id, name, username, status, created_at, updated_at FROM team_users ORDER BY name ASC"
        )->fetchAll();
        send_json($rows);
    }
    if ($method === 'POST' && $n === 1) {
        $b = body_json();
        $name = trim((string) ($b['name'] ?? ''));
        $username = trim((string) ($b['username'] ?? ''));
        $password = (string) ($b['password'] ?? '');
        if ($name === '' || $username === '' || $password === '') {
            fail('name, username and password are required');
        }
        $dup = $db->prepare("SELECT 1 FROM team_users WHERE username = ?");
        $dup->execute([$username]);
        if ($dup->fetchColumn()) {
            fail('That username is already taken', 409);
        }
        $id = new_id();
        $now = now_iso();
        $db->prepare(
            "INSERT INTO team_users (id, name, username, password_hash, status, created_at, updated_at)
             VALUES (?,?,?,?, 'active', ?, ?)"
        )->execute([$id, $name, $username, password_hash($password, PASSWORD_DEFAULT), $now, $now]);
        send_json(['id' => $id, 'name' => $name, 'username' => $username, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now], 201);
    }
    if ($n === 2) {
        $id = $seg[1];
        if ($method === 'PATCH') {
            $b = body_json();
            $sets = [];
            $vals = [];
            if (array_key_exists('name', $b)) {
                $sets[] = 'name = ?';
                $vals[] = trim((string) $b['name']);
            }
            if (array_key_exists('username', $b)) {
                $u = trim((string) $b['username']);
                $dup = $db->prepare("SELECT 1 FROM team_users WHERE username = ? AND id <> ?");
                $dup->execute([$u, $id]);
                if ($dup->fetchColumn()) {
                    fail('That username is already taken', 409);
                }
                $sets[] = 'username = ?';
                $vals[] = $u;
            }
            $teamPwChanged = false;
            if (array_key_exists('password', $b) && (string) $b['password'] !== '') {
                $sets[] = 'password_hash = ?';
                $vals[] = password_hash((string) $b['password'], PASSWORD_DEFAULT);
                $teamPwChanged = true;
            }
            $teamDisabled = false;
            if (array_key_exists('status', $b)) {
                $newStatus = $b['status'] === 'disabled' ? 'disabled' : 'active';
                $sets[] = 'status = ?';
                $vals[] = $newStatus;
                $teamDisabled = $newStatus === 'disabled';
            }
            if (!$sets) {
                fail('Nothing to update');
            }
            $sets[] = 'updated_at = ?';
            $vals[] = now_iso();
            $vals[] = $id;
            $db->prepare("UPDATE team_users SET " . implode(', ', $sets) . " WHERE id = ?")->execute($vals);
            // Disabling kills all of that user's sessions; a password change kills
            // them too but keeps the caller's own token (self-service rotation
            // shouldn't sign you out).
            if ($teamDisabled) {
                $db->prepare("DELETE FROM sessions WHERE user_kind = 'team' AND user_id = ?")->execute([$id]);
            } elseif ($teamPwChanged) {
                $db->prepare("DELETE FROM sessions WHERE user_kind = 'team' AND user_id = ? AND token <> ?")
                   ->execute([$id, bearer_token() ?? '']);
            }
            $st = $db->prepare("SELECT id, name, username, status, created_at, updated_at FROM team_users WHERE id = ?");
            $st->execute([$id]);
            send_json($st->fetch() ?: null);
        }
        if ($method === 'DELETE') {
            // Don't allow deleting the last remaining team account.
            $count = (int) $db->query("SELECT COUNT(*) FROM team_users WHERE status = 'active'")->fetchColumn();
            if ($count <= 1) {
                fail('Cannot remove the last team account', 409);
            }
            $db->prepare("DELETE FROM team_users WHERE id = ?")->execute([$id]);
            $db->prepare("DELETE FROM sessions WHERE user_kind = 'team' AND user_id = ?")->execute([$id]);
            no_content();
        }
    }
    fail('Not found', 404);
}

// ─── Everything below is workspace data: authenticated + client-scoped. ───
$ctx = require_auth();

// ── Content item helpers ──
const CONTENT_COLUMNS = [
    'date', 'day_of_week', 'type', 'post_format', 'media_type', 'media',
    'title', 'caption', 'drive_link', 'category_id', 'status', 'assigned_to',
    'notes', 'grid_position', 'is_festive', 'festival_name', 'calendar_sections',
];
function hydrate_content(array $r): array
{
    $sections = isset($r['calendar_sections']) ? json_decode($r['calendar_sections'], true) : null;
    if (!is_array($sections)) $sections = null;
    return [
        'id'            => $r['id'],
        'date'          => $r['date'],
        'day_of_week'   => $r['day_of_week'],
        'type'          => $r['type'],
        'post_format'   => $r['post_format'],
        'media_type'    => $r['media_type'],
        'media'         => ($r['media'] !== null && $r['media'] !== '') ? json_decode($r['media'], true) : [],
        'title'         => $r['title'],
        'caption'       => $r['caption'],
        'drive_link'    => $r['drive_link'],
        'category_id'   => $r['category_id'],
        'status'        => $r['status'],
        'assigned_to'   => $r['assigned_to'],
        'notes'         => $r['notes'],
        'grid_position' => $r['grid_position'] === null ? null : (int) $r['grid_position'],
        'is_festive'    => $sections ? in_array('festive', $sections, true) : ((int) ($r['is_festive'] ?? 0)) === 1,
        'festival_name' => $r['festival_name'] ?? null,
        'calendar_sections' => $sections,
        'approval_state'      => $r['approval_state'] ?? 'pending',
        'approval_updated_at' => $r['approval_updated_at'] ?? null,
        'approval_updated_by' => $r['approval_updated_by'] ?? null,
        'created_at'    => $r['created_at'],
        'updated_at'    => $r['updated_at'],
    ];
}
function encode_content_field(string $key, $value)
{
    if ($key === 'media') {
        return json_encode(is_array($value) ? $value : [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    if ($key === 'calendar_sections') {
        return $value === null ? null : json_encode($value);
    }
    if ($key === 'grid_position') {
        return ($value === null || $value === '') ? null : (int) $value;
    }
    if ($key === 'is_festive') {
        return $value ? 1 : 0;
    }
    if ($key === 'festival_name') {
        return ($value === null || trim((string) $value) === '') ? null : trim((string) $value);
    }
    return $value;
}

function validate_calendar_entry(PDO $db, string $clientId, array $entry): array
{
    if (array_key_exists('date', $entry)) {
        $date = $entry['date'];
        if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            fail('Choose a valid calendar date');
        }
        $entry['day_of_week'] = (new DateTimeImmutable($date))->format('l');
    }
    if (!array_key_exists('calendar_sections', $entry)) return $entry;

    $client = $db->prepare('SELECT calendar_sectioning FROM clients WHERE id = ?');
    $client->execute([$clientId]);
    if (!(bool) $client->fetchColumn()) fail('Calendar sections are unavailable for this workspace', 400);

    $sections = $entry['calendar_sections'];
    if (!is_array($sections) || array_values($sections) !== $sections || count($sections) < 1 || count($sections) > 2) {
        fail('Choose a primary section and at most one secondary section');
    }
    foreach ($sections as $section) {
        if (!in_array($section, ['festive', 'social', 'exhibition'], true)) fail('Invalid calendar section');
    }
    if (($sections[1] ?? null) === $sections[0]) fail('Choose two different sections');
    $entry['is_festive'] = in_array('festive', $sections, true);
    return $entry;
}
function content_by_id(string $id, string $clientId): ?array
{
    $st = pdo()->prepare("SELECT * FROM content_items WHERE id = ? AND client_id = ?");
    $st->execute([$id, $clientId]);
    $row = $st->fetch();
    return $row ? hydrate_content($row) : null;
}
/**
 * Is this date inside a finalized (locked) period for this workspace?
 *
 * "Finalize" existed only in the UI: the calendar hid the edit controls, but the
 * API happily accepted writes to a locked week. So a stale browser tab, a second
 * window opened before the lock, or any direct call could silently change content
 * the client had been told was final. This is the server-side half of the feature.
 */
function date_is_locked(PDO $db, string $clientId, ?string $date): bool
{
    if ($date === null || $date === '') {
        return false;
    }
    $st = $db->prepare(
        "SELECT 1 FROM period_locks
         WHERE client_id = ? AND start_date <= ? AND end_date >= ? LIMIT 1"
    );
    $st->execute([$clientId, $date, $date]);
    return (bool) $st->fetchColumn();
}

/** Refuse a write that targets a finalized date. 423 = Locked. */
function reject_if_locked(PDO $db, string $clientId, ?string $date, string $what): void
{
    if (date_is_locked($db, $clientId, $date)) {
        fail(
            $what . ' is inside a finalized period (' . $date . '). '
            . 'Unfinalize that week or month first, then try again.',
            423
        );
    }
}

/**
 * Drop a hardening .htaccess into the uploads folder (self-healing, like the
 * one api/data/ gets when the DB is opened).
 *
 * media/ can't simply be denied — the browser has to load the photos. So instead
 * of blocking reads we block EXECUTION: without this, an uploaded .php sits in a
 * web-served folder and Apache runs it as server code. The upload allow-list is
 * the primary defence; this is the second layer for anything already on disk, or
 * for a host where the allow-list is somehow bypassed.
 *
 * php_flag is only valid under mod_php (it 500s the whole folder under PHP-FPM),
 * hence the IfModule guards; the RemoveHandler/FilesMatch rules cover FPM.
 */
function harden_media_dir(string $dir): void
{
    $ht = $dir . '/.htaccess';
    if (is_file($ht)) {
        return;
    }
    @file_put_contents($ht, <<<'HTACCESS'
# Uploaded media. Readable by the browser, NEVER executed.
# Managed by api/index.php (harden_media_dir) — safe to leave in place.

<IfModule mod_php.c>
  php_flag engine off
</IfModule>
<IfModule mod_php7.c>
  php_flag engine off
</IfModule>
<IfModule mod_php8.c>
  php_flag engine off
</IfModule>

# Strip any handler that would execute these, then refuse to serve them at all.
RemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phps .cgi .pl .py .sh .shtml
RemoveType .php .phtml .phps .cgi .pl .py .sh .shtml

<FilesMatch "(?i)\.(php\d?|phtml|phps|cgi|pl|py|sh|shtml|htaccess|htpasswd)$">
  <IfModule mod_authz_core.c>
    Require all denied
  </IfModule>
  <IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
  </IfModule>
</FilesMatch>

Options -ExecCGI -Indexes

<IfModule mod_headers.c>
  Header set X-Content-Type-Options "nosniff"
</IfModule>
HTACCESS
    );
}

/**
 * Delete uploaded files that no content item references.
 *
 * Orphans are created by ordinary use: upload a photo then close the form,
 * navigate away, or lose the tab. The frontend cleans up the cases it can see,
 * but it can't cover a crashed browser — and on shared hosting these silently
 * accumulate against the disk quota until uploads start failing.
 *
 * Deliberately conservative:
 *  - only files older than ORPHAN_MIN_AGE (24h), so a file sitting in a form
 *    that's open right now is never touched;
 *  - only files referenced by NO item in ANY workspace;
 *  - rate-limited to once every 6h via a stamp file, so it isn't a full scan on
 *    every upload;
 *  - dotfiles (notably .htaccess) are always skipped.
 */
function sweep_orphan_media(PDO $db, string $dir): void
{
    $ORPHAN_MIN_AGE = 86400;   // 24 hours
    $SWEEP_INTERVAL = 21600;   // 6 hours

    $stamp = $dir . '/.last-sweep';
    $now = time();
    if (is_file($stamp) && ($now - (int) @filemtime($stamp)) < $SWEEP_INTERVAL) {
        return;
    }
    @touch($stamp);

    $files = @scandir($dir);
    if ($files === false) {
        return;
    }

    // Every filename any item still points at, across all workspaces.
    $referenced = [];
    try {
        foreach ($db->query("SELECT media FROM content_items WHERE media IS NOT NULL AND media != '' UNION ALL SELECT json_extract(data, '$.media') AS media FROM tracker_records WHERE kind='jobs'") as $r) {
            foreach (json_decode((string) $r['media'], true) ?: [] as $m) {
                if (is_string($m)) {
                    $referenced[basename($m)] = true;
                    continue;
                }
                // The master AND its web-sized derivative both count as
                // referenced — without the 'thumb' line the sweep would reap
                // every preview 24h after it was generated, silently putting
                // the grid back on the multi-megapixel originals.
                foreach (['path', 'url', 'thumb'] as $k) {
                    if (!empty($m[$k])) {
                        $referenced[basename((string) $m[$k])] = true;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        return; // never delete on a partial picture
    }

    foreach ($files as $f) {
        if ($f === '' || $f[0] === '.') {
            continue; // '.', '..', .htaccess, .last-sweep
        }
        $path = $dir . '/' . $f;
        if (!is_file($path)) {
            continue;
        }
        if (isset($referenced[$f])) {
            continue;
        }
        if (($now - (int) @filemtime($path)) < $ORPHAN_MIN_AGE) {
            continue; // too new — may belong to a form that's open right now
        }
        @unlink($path);
    }
}

/**
 * Make a web-sized copy of an uploaded image for GRID TILES.
 *
 * The client shoots at 8192x5464 / ~28 MB. A dozen of those is ~305 MB over the
 * wire and ~2 GB once decoded — past what a phone will hand Safari, so the grid
 * crawled or images silently dropped out. A 1920px long-edge copy is ~0.4 MB and
 * still 2.6 MP, far more than a ~375px tile needs.
 *
 * The ORIGINAL is never touched: it stays the download and the modal image.
 * Returns the thumb filename, or null when it couldn't/needn't be made (no gd,
 * unsupported type, or the source is already small) — callers must treat the
 * thumb as optional and fall back to the master.
 */
function make_thumbnail(string $dir, string $filename, int $maxEdge = 1920, int $quality = 88): ?string
{
    if (!extension_loaded('gd')) {
        return null; // host without gd — grid falls back to the master
    }
    $src = $dir . '/' . $filename;
    $info = @getimagesize($src);
    if ($info === false) {
        return null;
    }
    [$w, $h, $type] = $info;
    if ($w <= $maxEdge && $h <= $maxEdge) {
        return null; // already small enough to serve as-is
    }
    // A 45 MP source needs ~171 MB decoded. Bail out rather than OOM the request.
    $needed = $w * $h * 4 + 32 * 1024 * 1024;
    $limit = memory_limit_bytes();
    if ($limit > 0 && $needed > $limit) {
        return null;
    }
    switch ($type) {
        case IMAGETYPE_JPEG: $im = @imagecreatefromjpeg($src); break;
        case IMAGETYPE_PNG:  $im = @imagecreatefrompng($src);  break;
        case IMAGETYPE_WEBP: $im = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false; break;
        default: return null;
    }
    if (!$im) {
        return null;
    }
    $scale = $maxEdge / max($w, $h);
    $tw = max(1, (int) round($w * $scale));
    $th = max(1, (int) round($h * $scale));
    // imagecopyresampled, not imagescale: imagescale() returns false on very
    // large sources (it fails outright on these 45 MP frames), while
    // imagecopyresampled handles them and gives the better interpolation.
    $out = @imagecreatetruecolor($tw, $th);
    if (!$out) {
        return null;
    }
    if (!@imagecopyresampled($out, $im, 0, 0, 0, 0, $tw, $th, $w, $h)) {
        return null;
    }
    $thumbName = preg_replace('/\.[^.]+$/', '', $filename) . '.thumb.jpg';
    $ok = @imagejpeg($out, $dir . '/' . $thumbName, $quality);
    return $ok ? $thumbName : null;
}

/** memory_limit as bytes; 0 when unlimited. */
function memory_limit_bytes(): int
{
    $v = trim((string) ini_get('memory_limit'));
    if ($v === '' || $v === '-1') {
        return 0;
    }
    $unit = strtolower(substr($v, -1));
    $n = (int) $v;
    return match ($unit) { 'g' => $n * 1024 ** 3, 'm' => $n * 1024 ** 2, 'k' => $n * 1024, default => $n };
}

function delete_media_files(array $paths): void
{
    global $MEDIA_DIR;
    foreach ($paths as $p) {
        if (is_string($p) && $p !== '') {
            $q = pdo()->prepare('SELECT 1 FROM tracker_records WHERE data LIKE ? LIMIT 1');
            $q->execute(['%'.basename($p).'%']);
            if ($q->fetchColumn()) continue;
            $file = $MEDIA_DIR . '/' . basename($p);
            if (is_file($file) && !@unlink($file)) continue;
            $thumbnail = $MEDIA_DIR . '/' . pathinfo($p, PATHINFO_FILENAME) . '.thumb.jpg';
            if (is_file($thumbnail)) @unlink($thumbnail);
        }
    }
}

// ═══════════════════════════ CONTENT ═══════════════════════════
if ($r0 === 'content') {
    $clientId = require_client_scope($ctx);

    // ── Per-item review (client + team) ──
    if ($n === 3 && $seg[1] !== 'grid' && $seg[2] === 'approval' && $method === 'PUT') {
        $state = (string) (body_json()['state'] ?? '');
        if (!in_array($state, ['pending', 'approved', 'changes_requested'], true)) {
            fail('Invalid approval state');
        }
        $now = now_iso();
        $st = $db->prepare(
            "UPDATE content_items SET approval_state = ?, approval_updated_at = ?, approval_updated_by = ?
             WHERE id = ? AND client_id = ?"
        );
        $st->execute([$state, $now, $ctx['name'], $seg[1], $clientId]);
        if ($st->rowCount() === 0 && !content_by_id($seg[1], $clientId)) {
            fail('Not found', 404);
        }
        send_json(content_by_id($seg[1], $clientId));
    }
    if ($n >= 3 && $seg[1] !== 'grid' && $seg[2] === 'comments') {
        $itemId = $seg[1];
        if (!content_by_id($itemId, $clientId)) {
            fail('Not found', 404);
        }
        if ($method === 'GET' && $n === 3) {
            $st = $db->prepare(
                "SELECT id, content_id, author_kind, author_name, body, created_at
                 FROM content_comments WHERE client_id = ? AND content_id = ? ORDER BY created_at ASC"
            );
            $st->execute([$clientId, $itemId]);
            send_json($st->fetchAll());
        }
        if ($method === 'POST' && $n === 3) {
            $body = trim((string) (body_json()['body'] ?? ''));
            if ($body === '') {
                fail('Comment body is required');
            }
            $id = new_id();
            $now = now_iso();
            $db->prepare(
                "INSERT INTO content_comments (id, client_id, content_id, author_kind, author_id, author_name, body, created_at)
                 VALUES (?,?,?,?,?,?,?,?)"
            )->execute([$id, $clientId, $itemId, $ctx['kind'], $ctx['user_id'], $ctx['name'], $body, $now]);
            send_json([
                'id' => $id, 'content_id' => $itemId, 'author_kind' => $ctx['kind'],
                'author_name' => $ctx['name'], 'body' => $body, 'created_at' => $now,
            ], 201);
        }
        if ($method === 'DELETE' && $n === 4) {
            require_team($ctx); // only the team can remove comments
            $db->prepare("DELETE FROM content_comments WHERE id = ? AND client_id = ? AND content_id = ?")
               ->execute([$seg[3], $clientId, $itemId]);
            no_content();
        }
        fail('Not found', 404);
    }

    // ── Read (client + team) ──
    if ($method === 'GET' && $n === 2 && $seg[1] === 'grid') {
        $st = $db->prepare(
            "SELECT * FROM content_items WHERE client_id = ? AND type IN ('post','reel')
             ORDER BY (grid_position IS NULL) ASC, grid_position ASC, date ASC"
        );
        $st->execute([$clientId]);
        send_json(array_map('hydrate_content', $st->fetchAll()));
    }
    if ($method === 'GET' && $n === 1) {
        if (isset($_GET['date'])) {
            $st = $db->prepare(
                "SELECT * FROM content_items WHERE client_id = ? AND date = ?
                 ORDER BY date ASC, (grid_position IS NULL) ASC, grid_position ASC, created_at ASC"
            );
            $st->execute([$clientId, $_GET['date']]);
        } elseif (isset($_GET['start'], $_GET['end'])) {
            $st = $db->prepare(
                "SELECT * FROM content_items WHERE client_id = ? AND date >= ? AND date <= ?
                 ORDER BY date ASC, (grid_position IS NULL) ASC, grid_position ASC, created_at ASC"
            );
            $st->execute([$clientId, $_GET['start'], $_GET['end']]);
        } else {
            $st = $db->prepare(
                "SELECT * FROM content_items WHERE client_id = ?
                 ORDER BY date ASC, (grid_position IS NULL) ASC, grid_position ASC, created_at ASC"
            );
            $st->execute([$clientId]);
        }
        send_json(array_map('hydrate_content', $st->fetchAll()));
    }

    // ── Write (team only) ──
    if ($method === 'POST' && $n === 3 && $seg[1] === 'grid' && $seg[2] === 'reorder') {
        require_team($ctx);
        $ids = body_json()['orderedIds'] ?? [];
        if (!is_array($ids)) {
            $ids = [];
        }
        $db->beginTransaction();
        $st = $db->prepare("UPDATE content_items SET grid_position = ?, updated_at = ? WHERE id = ? AND client_id = ?");
        $now = now_iso();
        $i = 1;
        foreach ($ids as $id) {
            $st->execute([$i++, $now, $id, $clientId]);
        }
        $db->commit();
        no_content();
    }
    if ($method === 'POST' && $n === 1) {
        require_team($ctx);
        $b = body_json();
        if (empty($b['date']) || empty($b['type'])) {
            fail('date and type are required');
        }
        $b = validate_calendar_entry($db, $clientId, $b);
        reject_if_locked($db, $clientId, (string) $b['date'], 'That date');
        $id = new_id();
        $now = now_iso();
        $cols = ['id', 'client_id'];
        $ph = ['?', '?'];
        $vals = [$id, $clientId];
        foreach (CONTENT_COLUMNS as $c) {
            $cols[] = "`$c`";
            $ph[] = '?';
            $present = array_key_exists($c, $b);
            $default = $c === 'status' ? 'scheduled' : ($c === 'media' ? [] : null);
            $vals[] = encode_content_field($c, $present ? $b[$c] : $default);
        }
        $cols[] = 'created_at';
        $ph[] = '?';
        $vals[] = $now;
        $cols[] = 'updated_at';
        $ph[] = '?';
        $vals[] = $now;
        $db->prepare("INSERT INTO content_items (" . implode(',', $cols) . ") VALUES (" . implode(',', $ph) . ")")
           ->execute($vals);
        send_json(content_by_id($id, $clientId), 201);
    }
    if ($n === 2 && $seg[1] !== 'grid') {
        $id = $seg[1];
        if ($method === 'PATCH') {
            require_team($ctx);
            $b = validate_calendar_entry($db, $clientId, body_json());

            // A client approves SPECIFIC content. If the team then changes what
            // was reviewed, the old approval no longer applies — leaving it as
            // "approved" means the record claims the client signed off on a
            // caption/image they never saw. Reset to pending so it goes back
            // through review.
            //
            // Only fields the client actually sees count. Internal bookkeeping
            // (status, notes, grid_position, assignment, category) must NOT
            // invalidate an approval. We compare real values rather than reacting
            // to key presence, because the edit form submits the whole object on
            // save — reacting to presence alone would reset approvals on an
            // open-and-save-with-no-changes.
            $REVIEWED_FIELDS = ['date', 'type', 'post_format', 'media', 'title', 'caption'];
            $current = content_by_id($id, $clientId);

            // Finalized periods are read-only for PLANNED CONTENT — but not for
            // bookkeeping. LockIndicators.tsx tells the user "You can still mark
            // items done, but you can't change the planned content", and a locked
            // week is precisely the one being executed, so marking a post as
            // Posted has to keep working. Exempt patches that touch nothing but
            // these fields; extend the list deliberately, never casually.
            $LOCK_EXEMPT_FIELDS = ['status'];
            $touched = array_values(array_intersect(CONTENT_COLUMNS, array_keys($b)));
            $bookkeepingOnly = $touched !== [] && array_diff($touched, $LOCK_EXEMPT_FIELDS) === [];

            if ($current && !$bookkeepingOnly) {
                reject_if_locked($db, $clientId, $current['date'] ?? null, 'This item’s date');
            }
            // Moving an item ACROSS a lock boundary is always a content change,
            // even if the rest of the payload is bookkeeping.
            if (array_key_exists('date', $b)) {
                reject_if_locked($db, $clientId, (string) $b['date'], 'The new date');
            }

            $resetApproval = false;
            if ($current && ($current['approval_state'] ?? 'pending') !== 'pending') {
                foreach ($REVIEWED_FIELDS as $c) {
                    if (!array_key_exists($c, $b)) {
                        continue;
                    }
                    // Compare canonically: media is an array here and JSON in the
                    // DB, so normalise both through json_encode before comparing.
                    if (json_encode($b[$c]) !== json_encode($current[$c] ?? null)) {
                        $resetApproval = true;
                        break;
                    }
                }
            }

            $sets = [];
            $vals = [];
            foreach (CONTENT_COLUMNS as $c) {
                if (array_key_exists($c, $b)) {
                    $sets[] = "`$c` = ?";
                    $vals[] = encode_content_field($c, $b[$c]);
                }
            }
            // Set explicitly — approval_* are deliberately absent from
            // CONTENT_COLUMNS so they can't be patched directly by a caller.
            if ($resetApproval) {
                $sets[] = 'approval_state = ?';
                $vals[] = 'pending';
                $sets[] = 'approval_updated_at = ?';
                $vals[] = now_iso();
                $sets[] = 'approval_updated_by = ?';
                $vals[] = null;
            }
            $sets[] = 'updated_at = ?';
            $vals[] = now_iso();
            $vals[] = $id;
            $vals[] = $clientId;
            $db->prepare("UPDATE content_items SET " . implode(', ', $sets) . " WHERE id = ? AND client_id = ?")->execute($vals);
            $row = content_by_id($id, $clientId);
            if (!$row) fail('Not found', 404);
            send_json($row);
        }
        if ($method === 'DELETE') {
            require_team($ctx);
            // Deleting out of a finalized period is a content change like any
            // other — the client was told that week was final.
            $drow = $db->prepare("SELECT date FROM content_items WHERE id = ? AND client_id = ?");
            $drow->execute([$id, $clientId]);
            $ddate = $drow->fetchColumn();
            if ($ddate !== false) {
                reject_if_locked($db, $clientId, (string) $ddate, 'This item’s date');
            }
            // Derive the files to unlink from the row's OWN media (scoped to this
            // client) — never from caller-supplied paths, which could name another
            // workspace's files.
            $mrow = $db->prepare("SELECT media FROM content_items WHERE id = ? AND client_id = ?");
            $mrow->execute([$id, $clientId]);
            $mediaJson = $mrow->fetchColumn();
            $paths = [];
            if ($mediaJson) {
                foreach (json_decode((string) $mediaJson, true) ?: [] as $m) {
                    if (is_string($m)) {
                        $paths[] = $m;
                    } elseif (is_array($m) && isset($m['path'])) {
                        $paths[] = $m['path'];
                    }
                }
            }
            $db->prepare("DELETE FROM content_items WHERE id = ? AND client_id = ?")->execute([$id, $clientId]);
            $db->prepare("DELETE FROM content_comments WHERE content_id = ? AND client_id = ?")->execute([$id, $clientId]);
            delete_media_files($paths);
            no_content();
        }
    }
    fail('Not found', 404);
}

// ═══════════════════════════ DAY NOTES ═══════════════════════════
if ($r0 === 'day-notes' && $n === 2) {
    $clientId = require_client_scope($ctx);
    $date = $seg[1];
    if ($method === 'GET') {
        $st = $db->prepare("SELECT * FROM day_notes WHERE client_id = ? AND date = ?");
        $st->execute([$clientId, $date]);
        $row = $st->fetch();
        send_json($row ? [
            'date' => $row['date'], 'note' => $row['note'],
            'drive_link' => $row['drive_link'] ?? null,
            'updated_by' => $row['updated_by'], 'updated_at' => $row['updated_at'],
        ] : null);
    }
    if ($method === 'PUT') {
        require_team($ctx);
        $b = body_json();
        $note = (string) ($b['note'] ?? '');
        $drive = array_key_exists('drive_link', $b) ? ($b['drive_link'] ?: null) : null;
        $now = now_iso();
        $ex = $db->prepare("SELECT id FROM day_notes WHERE client_id = ? AND date = ?");
        $ex->execute([$clientId, $date]);
        $existing = $ex->fetchColumn();
        if ($existing) {
            $db->prepare("UPDATE day_notes SET note = ?, drive_link = ?, updated_at = ? WHERE id = ?")
               ->execute([$note, $drive, $now, $existing]);
        } else {
            $db->prepare("INSERT INTO day_notes (id, client_id, date, note, drive_link, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, NULL, ?)")
               ->execute([new_id(), $clientId, $date, $note, $drive, $now]);
        }
        send_json(['date' => $date, 'note' => $note, 'drive_link' => $drive, 'updated_by' => null, 'updated_at' => $now]);
    }
    fail('Method not allowed', 405);
}

// ═══════════════════════ DAY COMMENTS (client notes + team replies/ack) ═══════════════════════
if ($r0 === 'day-comments') {
    $clientId = require_client_scope($ctx);
    // GET /day-comments/:date — the thread for one day (client + team).
    if ($method === 'GET' && $n === 2) {
        $st = $db->prepare(
            "SELECT id, date, author_kind, author_name, body, acknowledged, acknowledged_by, created_at
             FROM day_comments WHERE client_id = ? AND date = ? ORDER BY created_at ASC"
        );
        $st->execute([$clientId, $seg[1]]);
        send_json(array_map(fn($r) => [
            'id'             => $r['id'],
            'date'           => $r['date'],
            'author_kind'    => $r['author_kind'],
            'author_name'    => $r['author_name'],
            'body'           => $r['body'],
            'acknowledged'   => (bool) (int) $r['acknowledged'],
            'acknowledged_by' => $r['acknowledged_by'],
            'created_at'     => $r['created_at'],
        ], $st->fetchAll()));
    }
    // POST /day-comments/:date — add a note (client) or a reply (team).
    if ($method === 'POST' && $n === 2) {
        $body = trim((string) (body_json()['body'] ?? ''));
        if ($body === '') {
            fail('Note cannot be empty');
        }
        $id = new_id();
        $now = now_iso();
        $db->prepare(
            "INSERT INTO day_comments (id, client_id, date, author_kind, author_id, author_name, body, acknowledged, created_at)
             VALUES (?,?,?,?,?,?,?,0,?)"
        )->execute([$id, $clientId, $seg[1], $ctx['kind'], $ctx['user_id'], $ctx['name'], $body, $now]);
        send_json([
            'id' => $id, 'date' => $seg[1], 'author_kind' => $ctx['kind'], 'author_name' => $ctx['name'],
            'body' => $body, 'acknowledged' => false, 'acknowledged_by' => null, 'created_at' => $now,
        ], 201);
    }
    // PATCH /day-comments/:id — team toggles "acknowledged" on a note.
    if ($method === 'PATCH' && $n === 2) {
        require_team($ctx);
        $ack = (bool) (body_json()['acknowledged'] ?? true);
        $st = $db->prepare("UPDATE day_comments SET acknowledged = ?, acknowledged_by = ? WHERE id = ? AND client_id = ?");
        $st->execute([$ack ? 1 : 0, $ack ? $ctx['name'] : null, $seg[1], $clientId]);
        if ($st->rowCount() === 0) {
            fail('Not found', 404);
        }
        no_content();
    }
    // DELETE /day-comments/:id — team only.
    if ($method === 'DELETE' && $n === 2) {
        require_team($ctx);
        $db->prepare("DELETE FROM day_comments WHERE id = ? AND client_id = ?")->execute([$seg[1], $clientId]);
        no_content();
    }
    fail('Not found', 404);
}

// ═══════════════════════════ CATEGORIES ═══════════════════════════
if ($r0 === 'categories') {
    $clientId = require_client_scope($ctx);
    if ($method === 'GET' && $n === 1) {
        $st = $db->prepare("SELECT * FROM categories WHERE client_id = ? ORDER BY name ASC");
        $st->execute([$clientId]);
        send_json($st->fetchAll());
    }
    if ($method === 'POST' && $n === 1) {
        require_team($ctx);
        $b = body_json();
        $id = new_id();
        $now = now_iso();
        $name = (string) ($b['name'] ?? '');
        $color = (string) ($b['color'] ?? '#888888');
        $db->prepare("INSERT INTO categories (id, client_id, name, color, created_at) VALUES (?,?,?,?,?)")
           ->execute([$id, $clientId, $name, $color, $now]);
        send_json(['id' => $id, 'name' => $name, 'color' => $color, 'created_at' => $now], 201);
    }
    if ($n === 2) {
        $id = $seg[1];
        if ($method === 'PATCH') {
            require_team($ctx);
            $b = body_json();
            $sets = [];
            $vals = [];
            foreach (['name', 'color'] as $c) {
                if (array_key_exists($c, $b)) {
                    $sets[] = "`$c` = ?";
                    $vals[] = $b[$c];
                }
            }
            if ($sets) {
                $vals[] = $id;
                $vals[] = $clientId;
                $db->prepare("UPDATE categories SET " . implode(', ', $sets) . " WHERE id = ? AND client_id = ?")->execute($vals);
            }
            $st = $db->prepare("SELECT * FROM categories WHERE id = ? AND client_id = ?");
            $st->execute([$id, $clientId]);
            send_json($st->fetch() ?: null);
        }
        if ($method === 'DELETE') {
            require_team($ctx);
            $db->prepare("DELETE FROM categories WHERE id = ? AND client_id = ?")->execute([$id, $clientId]);
            no_content();
        }
    }
    fail('Not found', 404);
}

// ═══════════════════════════ TEAM MEMBERS (assignees) ═══════════════════════════
if ($r0 === 'team-members') {
    $clientId = require_client_scope($ctx);
    if ($method === 'GET' && $n === 1) {
        $st = $db->prepare("SELECT * FROM team_members WHERE client_id = ? ORDER BY name ASC");
        $st->execute([$clientId]);
        send_json($st->fetchAll());
    }
    if ($method === 'POST' && $n === 1) {
        require_team($ctx);
        $id = new_id();
        $now = now_iso();
        $name = (string) (body_json()['name'] ?? '');
        $db->prepare("INSERT INTO team_members (id, client_id, name, created_at) VALUES (?,?,?,?)")
           ->execute([$id, $clientId, $name, $now]);
        send_json(['id' => $id, 'name' => $name, 'created_at' => $now], 201);
    }
    if ($n === 2) {
        $id = $seg[1];
        if ($method === 'PATCH') {
            require_team($ctx);
            $name = (string) (body_json()['name'] ?? '');
            $db->prepare("UPDATE team_members SET name = ? WHERE id = ? AND client_id = ?")->execute([$name, $id, $clientId]);
            $st = $db->prepare("SELECT * FROM team_members WHERE id = ? AND client_id = ?");
            $st->execute([$id, $clientId]);
            send_json($st->fetch() ?: null);
        }
        if ($method === 'DELETE') {
            require_team($ctx);
            $db->prepare("DELETE FROM team_members WHERE id = ? AND client_id = ?")->execute([$id, $clientId]);
            no_content();
        }
    }
    fail('Not found', 404);
}

// ═══════════════════════════ APP INFO ═══════════════════════════
if ($r0 === 'app-info' && $n === 1) {
    $clientId = require_client_scope($ctx);
    if ($method === 'GET') {
        $st = $db->prepare("SELECT * FROM app_info WHERE client_id = ?");
        $st->execute([$clientId]);
        $row = $st->fetch();
        send_json($row ? ['id' => $row['id'], 'content' => $row['content'], 'updated_at' => $row['updated_at']] : null);
    }
    if ($method === 'PUT') {
        require_team($ctx);
        $content = (string) (body_json()['content'] ?? '');
        $now = now_iso();
        $ex = $db->prepare("SELECT id FROM app_info WHERE client_id = ?");
        $ex->execute([$clientId]);
        $existing = $ex->fetchColumn();
        if ($existing) {
            $db->prepare("UPDATE app_info SET content = ?, updated_at = ? WHERE id = ?")->execute([$content, $now, $existing]);
            $id = $existing;
        } else {
            $id = new_id();
            $db->prepare("INSERT INTO app_info (id, client_id, content, updated_at) VALUES (?, ?, ?, ?)")->execute([$id, $clientId, $content, $now]);
        }
        send_json(['id' => $id, 'content' => $content, 'updated_at' => $now]);
    }
    fail('Method not allowed', 405);
}

// ═══════════════════════════ SPECIAL DAYS ═══════════════════════════
if ($r0 === 'special-days') {
    $clientId = require_client_scope($ctx);
    if ($method === 'GET' && $n === 1) {
        if (isset($_GET['start'], $_GET['end'])) {
            $st = $db->prepare("SELECT * FROM special_days WHERE client_id = ? AND date >= ? AND date <= ? ORDER BY date ASC, created_at ASC");
            $st->execute([$clientId, $_GET['start'], $_GET['end']]);
        } else {
            $st = $db->prepare("SELECT * FROM special_days WHERE client_id = ? ORDER BY date ASC, created_at ASC");
            $st->execute([$clientId]);
        }
        send_json($st->fetchAll());
    }
    if ($method === 'POST' && $n === 1) {
        require_team($ctx);
        $b = body_json();
        $id = new_id();
        $now = now_iso();
        $date = $b['date'] ?? null;
        $label = (string) ($b['label'] ?? '');
        $color = (string) ($b['color'] ?? '#FBDDD4');
        $db->prepare("INSERT INTO special_days (id, client_id, date, label, color, created_at) VALUES (?,?,?,?,?,?)")
           ->execute([$id, $clientId, $date, $label, $color, $now]);
        send_json(['id' => $id, 'date' => $date, 'label' => $label, 'color' => $color, 'created_at' => $now], 201);
    }
    if ($method === 'DELETE' && $n === 2) {
        require_team($ctx);
        $db->prepare("DELETE FROM special_days WHERE id = ? AND client_id = ?")->execute([$seg[1], $clientId]);
        no_content();
    }
    fail('Not found', 404);
}

// ═══════════════════════════ PERIOD LOCKS ═══════════════════════════
if ($r0 === 'locks') {
    $clientId = require_client_scope($ctx);
    if ($method === 'GET' && $n === 1) {
        if (isset($_GET['start'], $_GET['end'])) {
            $st = $db->prepare("SELECT * FROM period_locks WHERE client_id = ? AND start_date <= ? AND end_date >= ? ORDER BY start_date ASC");
            $st->execute([$clientId, $_GET['end'], $_GET['start']]);
        } else {
            $st = $db->prepare("SELECT * FROM period_locks WHERE client_id = ? ORDER BY start_date ASC");
            $st->execute([$clientId]);
        }
        send_json($st->fetchAll());
    }
    if ($method === 'POST' && $n === 1) {
        require_team($ctx);
        $b = body_json();
        $id = new_id();
        $now = now_iso();
        $row = [
            'id'           => $id,
            'client_id'    => $clientId,
            'scope'        => $b['scope'] ?? 'range',
            'start_date'   => $b['start_date'] ?? null,
            'end_date'     => $b['end_date'] ?? null,
            'finalized_by' => $b['finalized_by'] ?? null,
            'finalized_at' => $now,
            'note'         => $b['note'] ?? null,
        ];
        $db->prepare(
            "INSERT INTO period_locks (id, client_id, scope, start_date, end_date, finalized_by, finalized_at, note)
             VALUES (?,?,?,?,?,?,?,?)"
        )->execute(array_values($row));
        unset($row['client_id']);
        send_json($row, 201);
    }
    if ($method === 'DELETE' && $n === 2) {
        require_team($ctx);
        $db->prepare("DELETE FROM period_locks WHERE id = ? AND client_id = ?")->execute([$seg[1], $clientId]);
        no_content();
    }
    fail('Not found', 404);
}

// ═══════════════════════════ MEDIA ═══════════════════════════
// Files live on disk and are served by Apache at /media/<file>. Uploads/deletes
// are team-only (clients are review-only).
if ($r0 === 'media') {
    $clientId = require_client_scope($ctx); // must be operating inside a workspace
    require_team($ctx);
    if ($method === 'POST' && $n === 1) {
        // A file bigger than post_max_size never reaches us: PHP discards the
        // whole request body BEFORE this script runs, leaving $_FILES and $_POST
        // empty. The UPLOAD_ERR_INI_SIZE branch below can't catch that (there is
        // no file entry to inspect), so without this check the most common
        // real-world failure reports the useless "No file uploaded".
        // A non-zero Content-Length with nothing parsed is the signature.
        $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($contentLength > 0 && empty($_FILES) && empty($_POST)) {
            $limit = ini_get('post_max_size');
            fail(
                'File is too large for this server (sent ' . round($contentLength / 1048576, 1)
                . ' MB, limit is ' . $limit . '). Raise post_max_size and upload_max_filesize'
                . ' — see DEPLOY-CPANEL.md, "Large video uploads".',
                413
            );
        }
        if (empty($_FILES['file'])) {
            fail('No file uploaded');
        }
        $f = $_FILES['file'];
        if ($f['error'] !== UPLOAD_ERR_OK) {
            // Every PHP upload error used to collapse to "Upload failed
            // (error 7)" — a bare number nobody can act on. Each of these has a
            // different cause and a different fix, so say which.
            switch ($f['error']) {
                case UPLOAD_ERR_INI_SIZE:
                case UPLOAD_ERR_FORM_SIZE:
                    fail(
                        'File is larger than this server allows (limit is '
                        . ini_get('upload_max_filesize') . '). Raise upload_max_filesize'
                        . ' and post_max_size — see DEPLOY-CPANEL.md, "Large video uploads".',
                        413
                    );
                    // no break — fail() exits
                case UPLOAD_ERR_PARTIAL:
                    fail('The upload was cut off before it finished. Check the connection and try again.', 400);
                case UPLOAD_ERR_NO_FILE:
                    fail('No file was selected.', 400);
                case UPLOAD_ERR_NO_TMP_DIR:
                    fail('The server has no temp folder for uploads (upload_tmp_dir is missing or unwritable). This needs fixing on the host.', 500);
                case UPLOAD_ERR_CANT_WRITE:
                    fail('The server ran out of disk space (or the media folder isn’t writable), so the file couldn’t be saved. Free up space on the hosting account and try again.', 507);
                case UPLOAD_ERR_EXTENSION:
                    fail('A PHP extension blocked this upload. This needs fixing on the host.', 500);
                default:
                    fail('Upload failed (PHP error code ' . $f['error'] . ').', 400);
            }
        }
        if (!is_dir($MEDIA_DIR) && !@mkdir($MEDIA_DIR, 0755, true) && !is_dir($MEDIA_DIR)) {
            fail('Could not create media folder on the server', 500);
        }
        if (!is_writable($MEDIA_DIR)) {
            fail('Media folder is not writable. chmod it to 755 (see DEPLOY-CPANEL.md).', 500);
        }
        harden_media_dir($MEDIA_DIR);

        // EXTENSION ALLOW-LIST. Previously ANY alphanumeric extension was
        // accepted, so a .php upload landed in a web-served folder and was
        // executed by Apache as server code — remote code execution from the
        // upload form. An allow-list is the primary defence because it works on
        // every host regardless of web-server config; harden_media_dir() is the
        // belt-and-braces second layer.
        //
        // The list mirrors exactly what the frontend can actually display
        // (IMG_RE / VID_RE in GridView.tsx and FeedPost.tsx). Anything outside
        // it would upload "successfully" and then render as a blank tile, so
        // rejecting it with a clear message is strictly better. SVG is excluded
        // deliberately: it can carry script, Instagram doesn't accept it, and it
        // would be served from our own origin.
        $ALLOWED_EXT = [
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', // images
            'mp4', 'mov', 'm4v', 'webm',                        // video
        ];
        $ext = strtolower((string) pathinfo($f['name'], PATHINFO_EXTENSION));
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?: '';
        if (!in_array($ext, $ALLOWED_EXT, true)) {
            fail(
                'That file type isn’t supported' . ($ext !== '' ? ' (.' . $ext . ')' : '')
                . '. Photos: JPG, PNG, GIF, WEBP, AVIF, BMP. Videos: MP4, MOV, M4V, WEBM.'
                . ' iPhone HEIC photos need exporting as JPG first.',
                415
            );
        }
        $thumbnail = $_FILES['thumbnail'] ?? null;
        if ($thumbnail !== null) {
            if ($invoiceUpload || $thumbnail['error'] !== UPLOAD_ERR_OK || $thumbnail['size'] > 1024 * 1024) {
                fail('The thumbnail must be a JPEG smaller than 1 MB.', 400);
            }
            $image = @getimagesize($thumbnail['tmp_name']);
            if (!$image || $image[2] !== IMAGETYPE_JPEG || max($image[0], $image[1]) > 1920) {
                fail('The thumbnail must be a JPEG with a longest edge of 1920 pixels or less.', 415);
            }
        }
        $filename = bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $MEDIA_DIR . '/' . $filename)) {
            fail('Could not save the uploaded file', 500);
        }
        if ($thumbnail !== null) {
            $thumbName = pathinfo($filename, PATHINFO_FILENAME) . '.thumb.jpg';
            if (!move_uploaded_file($thumbnail['tmp_name'], $MEDIA_DIR . '/' . $thumbName)) {
                @unlink($MEDIA_DIR . '/' . $filename);
                fail('Could not save the thumbnail.', 500);
            }
        } else {
            $thumbName = make_thumbnail($MEDIA_DIR, $filename);
        }

        // Opportunistic housekeeping, rate-limited to once every 6h.
        sweep_orphan_media($db, $MEDIA_DIR);

        $payload = [
            'url'  => $MEDIA_URL . '/' . $filename,
            'path' => $filename,
            'name' => $f['name'],
        ];
        if ($thumbName !== null) {
            $payload['thumb'] = $MEDIA_URL . '/' . $thumbName;
        }
        $db->prepare('INSERT OR REPLACE INTO tracker_uploads(path,client_id) VALUES(?,?)')->execute([$filename,$clientId]);
        send_json($payload, 201);
    }
    if ($method === 'DELETE' && $n === 2) {
        $name = basename($seg[1]);
        // Never let a caller remove the folder's own dotfiles — .htaccess is what
        // stops uploads being executed, and .last-sweep paces the orphan sweep.
        // basename() already blocks traversal; this blocks the folder's plumbing.
        if ($name === '' || $name[0] === '.') {
            fail('Not found', 404);
        }
        $trackerRef = $db->prepare('SELECT 1 FROM tracker_records WHERE data LIKE ? LIMIT 1');
        $trackerRef->execute(['%'.$name.'%']);
        if ($trackerRef->fetchColumn()) no_content(); // Saved tracker attachments must survive form removals until the record is saved.
        $like = '%' . $name . '%';
        // Delete only files that belong to THIS workspace, or that no workspace
        // references yet (a fresh upload removed before saving). Never another
        // client's referenced media — even though filenames are random.
        $mine = $db->prepare("SELECT 1 FROM content_items WHERE client_id = ? AND media LIKE ? LIMIT 1");
        $mine->execute([$clientId, $like]);
        $byMe = (bool) $mine->fetchColumn();
        $any = $db->prepare("SELECT 1 FROM content_items WHERE media LIKE ? LIMIT 1");
        $any->execute([$like]);
        $byAnyone = (bool) $any->fetchColumn();
        if ($byMe || !$byAnyone) {
            $file = $MEDIA_DIR . '/' . $name;
            if (is_file($file)) {
                @unlink($file);
            }
        }
        no_content();
    }
    fail('Not found', 404);
}

fail('Not found', 404);
