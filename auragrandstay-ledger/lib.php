<?php
// Core helpers for the Aura Grand Stay ledger: config, database, encryption, sign-in, PINs,
// email, access control and the document store. Not reachable from the web.
declare(strict_types=1);
if (!defined('LEDGER')) { http_response_code(404); exit; }

const CITIES      = ['Madurai']; // add a city here to support it again
const COLLECTIONS = ['bookings', 'units', 'expenses', 'config', 'icalfeeds'];
const ROLES       = ['admin' => 'Admin · everything', 'manager' => 'Manager · view and add entries', 'viewer' => 'Viewer · view only'];
const MAX_FAILS   = 5;            // wrong PINs before a username is locked
const LOCK_SECS   = 15 * 60;
const IP_FAILS    = 20;           // wrong PINs from one address per window
const IP_WINDOW   = 15 * 60;
const RESETS_PER_HOUR_USER = 3;   // forgot-PIN emails
const TEMP_PIN_RESET = 3600;      // a Forgot-PIN code works for 1 hour
const TEMP_PIN_WELCOME = 7 * 86400; // a new person's first PIN works for 7 days
const RESETS_PER_HOUR_IP   = 10;
const IDLE_SECS   = 8 * 3600;     // signed out after 8 hours idle
const MAX_SESSION = 7 * 86400;    // and after 7 days in any case

// ---- config & database ------------------------------------------------------
function cfg(): array {
    static $c = null;
    if ($c !== null) return $c;
    // config may live one folder above the web root (safest) or next to this file
    $env = PHP_SAPI === 'cli' ? (string)getenv('LEDGER_CONFIG') : ''; // tests only
    foreach (array_filter([$env, dirname(__DIR__) . '/ledger-config.php', __DIR__ . '/config.php']) as $f) {
        if (is_file($f)) { $c = require $f; return $c; }
    }
    http_response_code(500);
    exit('The ledger is not configured yet. Copy config.sample.php to config.php and fill it in.');
}

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $d = cfg()['db'];
    $pdo = ($d['driver'] ?? 'mysql') === 'sqlite'
        ? new PDO('sqlite:' . $d['path'])
        : new PDO("mysql:host={$d['host']};dbname={$d['name']};charset=utf8mb4", $d['user'], $d['pass']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
}
function is_sqlite(): bool { return (cfg()['db']['driver'] ?? 'mysql') === 'sqlite'; }
function q(string $sql, array $args = []): PDOStatement { $st = db()->prepare($sql); $st->execute($args); return $st; }

function create_tables(): void {
    $pk = is_sqlite() ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $text = is_sqlite() ? 'TEXT' : 'MEDIUMTEXT';
    $e = is_sqlite() ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    foreach ([
        "CREATE TABLE IF NOT EXISTS ags_users (id $pk, username VARCHAR(40) NOT NULL UNIQUE, name VARCHAR(80) NOT NULL,
          email VARCHAR(160) NOT NULL DEFAULT '', phone VARCHAR(20) NOT NULL DEFAULT '', pin_hash VARCHAR(255) NOT NULL,
          temp_hash VARCHAR(255) NOT NULL DEFAULT '', temp_expires INT NOT NULL DEFAULT 0, pin_version INT NOT NULL DEFAULT 1,
          must_change INT NOT NULL DEFAULT 1, role VARCHAR(10) NOT NULL, active INT NOT NULL DEFAULT 1,
          fails INT NOT NULL DEFAULT 0, locked_until INT NOT NULL DEFAULT 0, last_login INT NOT NULL DEFAULT 0, created_at INT NOT NULL)$e",
        "CREATE TABLE IF NOT EXISTS ags_access (user_id INT NOT NULL, city VARCHAR(20) NOT NULL, unit_id VARCHAR(160) NOT NULL,
          PRIMARY KEY (user_id, city, unit_id))$e",
        "CREATE TABLE IF NOT EXISTS ags_docs (city VARCHAR(20) NOT NULL, coll VARCHAR(40) NOT NULL, id VARCHAR(160) NOT NULL,
          data $text NOT NULL, version INT NOT NULL DEFAULT 1, updated_at INT NOT NULL, updated_by VARCHAR(80) NOT NULL DEFAULT '',
          PRIMARY KEY (city, coll, id))$e",
        "CREATE TABLE IF NOT EXISTS ags_revs (city VARCHAR(20) NOT NULL PRIMARY KEY, rev INT NOT NULL DEFAULT 0)$e",
        "CREATE TABLE IF NOT EXISTS ags_events (kind VARCHAR(20) NOT NULL, subject VARCHAR(80) NOT NULL, at INT NOT NULL)$e",
        "CREATE TABLE IF NOT EXISTS ags_audit (id $pk, at INT NOT NULL, who VARCHAR(80) NOT NULL, action VARCHAR(40) NOT NULL,
          city VARCHAR(20) NOT NULL DEFAULT '', target VARCHAR(200) NOT NULL DEFAULT '', detail VARCHAR(255) NOT NULL DEFAULT '')$e",
        "CREATE TABLE IF NOT EXISTS ags_settings (k VARCHAR(60) NOT NULL PRIMARY KEY, v $text NOT NULL)$e",
        "CREATE TABLE IF NOT EXISTS ags_mailboxes (id $pk, label VARCHAR(80) NOT NULL, email VARCHAR(160) NOT NULL,
          host VARCHAR(120) NOT NULL, port INT NOT NULL DEFAULT 993, secret_enc $text NOT NULL, schedule VARCHAR(20) NOT NULL,
          enabled INT NOT NULL DEFAULT 1, last_run INT NOT NULL DEFAULT 0, next_run INT NOT NULL DEFAULT 0,
          last_status VARCHAR(20) NOT NULL DEFAULT '', last_summary VARCHAR(255) NOT NULL DEFAULT '')$e",
        "CREATE TABLE IF NOT EXISTS ags_mail_seen (mailbox_id INT NOT NULL, msg_key VARCHAR(64) NOT NULL, at INT NOT NULL,
          outcome VARCHAR(20) NOT NULL, PRIMARY KEY (mailbox_id, msg_key))$e",
        "CREATE TABLE IF NOT EXISTS ags_mail_review (id $pk, mailbox_id INT NOT NULL, msg_key VARCHAR(64) NOT NULL, at INT NOT NULL,
          subject VARCHAR(255) NOT NULL, reason VARCHAR(255) NOT NULL)$e",
    ] as $sql) db()->exec($sql);
}

// ---- settings & secrets -----------------------------------------------------
function setting(string $k, $default = null) {
    $r = q('SELECT v FROM ags_settings WHERE k = ?', [$k])->fetch();
    return $r ? json_decode($r['v'], true) : $default;
}
function set_setting(string $k, $v): void {
    $j = json_encode($v, JSON_UNESCAPED_UNICODE);
    if (q('UPDATE ags_settings SET v = ? WHERE k = ?', [$j, $k])->rowCount() === 0 && !q('SELECT 1 FROM ags_settings WHERE k = ?', [$k])->fetch()) {
        q('INSERT INTO ags_settings (k, v) VALUES (?, ?)', [$k, $j]);
    }
}
function secret_key(): string {
    $k = base64_decode((string)(cfg()['secret_key'] ?? ''), true);
    if ($k === false || strlen($k) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) throw new RuntimeException('secret_key in config is missing or invalid');
    return $k;
}
function encrypt_secret(string $plain): string {
    $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($n . sodium_crypto_secretbox($plain, $n, secret_key()));
}
function decrypt_secret(string $enc): string {
    $raw = base64_decode($enc, true);
    if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return '';
    $p = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), secret_key());
    return $p === false ? '' : $p;
}

function audit(string $who, string $action, string $city = '', string $target = '', string $detail = ''): void {
    q('INSERT INTO ags_audit (at, who, action, city, target, detail) VALUES (?, ?, ?, ?, ?, ?)',
      [time(), mb_substr($who, 0, 80), $action, $city, mb_substr($target, 0, 200), mb_substr($detail, 0, 255)]);
}

// rate-limit bookkeeping: kind = login_ip | reset_ip | reset_user
function count_events(string $kind, string $subject, int $window): int {
    q('DELETE FROM ags_events WHERE at < ?', [time() - 86400]);
    return (int)q('SELECT COUNT(*) AS n FROM ags_events WHERE kind = ? AND subject = ? AND at >= ?', [$kind, $subject, time() - $window])->fetch()['n'];
}
function add_event(string $kind, string $subject): void { q('INSERT INTO ags_events (kind, subject, at) VALUES (?, ?, ?)', [$kind, mb_substr($subject, 0, 80), time()]); }
function client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 64); }

// ---- PINs ---------------------------------------------------------------------
function pin_problem(string $pin): ?string {
    if (!preg_match('/^\d{6}$/', $pin)) return 'PIN must be exactly 6 digits.';
    if (preg_match('/^(\d)\1{5}$/', $pin)) return 'PIN cannot be the same digit six times.';
    foreach (['012345', '123456', '234567', '345678', '456789', '987654', '876543', '765432', '654321', '543210', '121212', '112233', '102030'] as $weak) {
        if ($pin === $weak) return 'That PIN is too easy to guess. Pick another.';
    }
    return null;
}
function temp_pin(): string {
    do { $p = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT); } while (pin_problem($p));
    return $p;
}
function normalize_phone(string $raw): string {
    $d = preg_replace('/\D+/', '', $raw);
    if (strlen($d) === 10) $d = '91' . $d;             // Indian mobile without country code
    if (strlen($d) === 11 && $d[0] === '0') $d = '91' . substr($d, 1);
    return (strlen($d) >= 11 && strlen($d) <= 15) ? $d : '';
}
function mask_phone(string $p): string { return $p === '' ? '' : '+' . substr($p, 0, 2) . ' ••••• ' . substr($p, -4); }

// ---- email (SMTP: Gmail with an app password, or any mailbox) -------------------
function mail_ready(): bool { $m = setting('smtp', []); return !empty($m['host']) && !empty($m['user']) && !empty($m['pass_enc']); }
final class SmtpClient {
    private $s;
    public function __construct(string $host, int $port, string $security, int $timeout = 20) {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $scheme = $security === 'ssl' ? 'ssl://' : 'tcp://';
        $this->s = @stream_socket_client("$scheme$host:$port", $en, $es, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->s) throw new RuntimeException("Could not connect to the mail server $host:$port ($es)");
        stream_set_timeout($this->s, $timeout);
        $this->expect(220);
        $this->cmd('EHLO ' . ($_SERVER['SERVER_NAME'] ?? 'ledger.local'), 250);
        if ($security === 'starttls') {
            $this->cmd('STARTTLS', 220);
            if (!stream_socket_enable_crypto($this->s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('Could not start a secure connection');
            $this->cmd('EHLO ' . ($_SERVER['SERVER_NAME'] ?? 'ledger.local'), 250);
        }
    }
    private function expect(int $code): string {
        $all = '';
        while (($l = fgets($this->s)) !== false) { $all .= $l; if (strlen($l) < 4 || $l[3] !== '-') break; }
        if ((int)substr($all, 0, 3) !== $code) throw new RuntimeException('Mail server said: ' . trim(substr($all, 0, 200)));
        return $all;
    }
    public function cmd(string $c, int $code): string { fwrite($this->s, $c . "\r\n"); return $this->expect($code); }
    public function login(string $user, string $pass): void {
        $this->cmd('AUTH LOGIN', 334); $this->cmd(base64_encode($user), 334);
        try { $this->cmd(base64_encode($pass), 235); } catch (RuntimeException $e) { throw new RuntimeException('The mail server refused the email login. Check the address and password.'); }
    }
    public function send(string $from, string $to, string $data): void {
        $this->cmd("MAIL FROM:<$from>", 250); $this->cmd("RCPT TO:<$to>", 250); $this->cmd('DATA', 354);
        fwrite($this->s, str_replace("\n.", "\n..", $data) . "\r\n.\r\n"); $this->expect(250);
    }
    public function quit(): void { try { $this->cmd('QUIT', 221); } catch (Throwable $e) {} @fclose($this->s); }
}
/** Sends a plain-text email. Returns [ok, error]. */
function send_email(string $to, string $subject, string $text): array {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n<>]/', $to)) return [false, 'No valid email address on this account'];
    if (!empty(cfg()['mail_test_log'])) { // local testing only: write instead of sending
        file_put_contents(cfg()['mail_test_log'], json_encode(['to' => $to, 'subject' => $subject, 'text' => $text, 'at' => time()]) . "\n", FILE_APPEND);
        return [true, null];
    }
    if (!mail_ready()) return [false, 'Email sending is not set up yet'];
    $m = setting('smtp', []);
    $from = $m['from'] ?: $m['user']; $fromName = $m['from_name'] ?: 'Aura Grand Stay';
    $domain = substr(strrchr($from, '@') ?: '@ledger.local', 1);
    $data = implode("\r\n", [
        'From: =?UTF-8?B?' . base64_encode($fromName) . "?= <$from>", "To: <$to>",
        'Subject: =?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], '', $subject)) . '?=',
        'Date: ' . date('r'), 'Message-ID: <' . bin2hex(random_bytes(12)) . "@$domain>",
        'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64', 'Auto-Submitted: auto-generated',
        '', rtrim(chunk_split(base64_encode($text), 76, "\r\n"))]);
    try {
        $c = new SmtpClient($m['host'], (int)($m['port'] ?: 465), $m['security'] ?: 'ssl');
        $c->login($m['user'], decrypt_secret($m['pass_enc']));
        $c->send($from, $to, $data);
        $c->quit();
        return [true, null];
    } catch (Throwable $e) { return [false, $e->getMessage()]; }
}
function ledger_url(): string {
    $host = preg_replace('/[^A-Za-z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'ledger.auragrandstay.in'));
    return 'https://' . $host . '/';
}
function pin_email(array $u, string $pin, string $why): array {
    $mins = $why === 'reset' ? '1 hour' : '7 days';
    $intro = $why === 'reset' ? 'Someone (hopefully you) asked for a new PIN for the Aura Grand Stay ledger.'
        : ($why === 'admin' ? 'Your admin has reset your PIN for the Aura Grand Stay ledger.' : 'You have been given access to the Aura Grand Stay booking ledger.');
    $text = "Hi {$u['name']},\n\n$intro\n\nUsername: {$u['username']}\nTemporary PIN: $pin\n\nSign in at " . ledger_url() .
        " with this PIN within $mins, then choose your own 6-digit PIN.\n\n" .
        ($why === 'reset' ? "If you didn't ask for this, ignore this email: your current PIN still works.\n\n" : '') .
        "Never share your PIN. The Aura Grand Stay team will never ask for it.\n";
    return send_email($u['email'], 'Your Aura Grand Stay ledger PIN', $text);
}
function mask_email(string $e): string { if ($e === '' || !str_contains($e, '@')) return ''; [$a, $d] = explode('@', $e, 2); return substr($a, 0, 2) . str_repeat('•', max(1, strlen($a) - 2)) . '@' . $d; }

// ---- sessions & users -----------------------------------------------------------
function security_headers(): void {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; img-src 'self' data: blob:; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");
}

function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name($https ? '__Host-ags_ledger' : 'ags_ledger');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
    ini_set('session.use_strict_mode', '1');
    session_start();
    $now = time();
    if (isset($_SESSION['seen']) && ($now - $_SESSION['seen'] > IDLE_SECS || $now - ($_SESSION['born'] ?? $now) > MAX_SESSION)) {
        $_SESSION = []; session_regenerate_id(true);
    }
    $_SESSION['seen'] = $now;
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));
}
function csrf_ok(?string $given): bool { return hash_equals((string)($_SESSION['csrf'] ?? ''), (string)$given); }

function load_user(int $id): ?array {
    $u = q('SELECT * FROM ags_users WHERE id = ?', [$id])->fetch();
    if (!$u) return null;
    $u['access'] = q('SELECT city, unit_id FROM ags_access WHERE user_id = ?', [$id])->fetchAll();
    return $u;
}
function current_user(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $u = load_user((int)$_SESSION['uid']);
    // a PIN change or reset signs out every other session
    if (!$u || !(int)$u['active'] || (int)$u['pin_version'] !== (int)($_SESSION['pv'] ?? -1)) { $_SESSION = []; return null; }
    return $u;
}
function sign_in(array $u): void {
    session_regenerate_id(true);
    $_SESSION = ['uid' => (int)$u['id'], 'pv' => (int)$u['pin_version'], 'born' => time(), 'seen' => time(), 'csrf' => bin2hex(random_bytes(24))];
}

/** Returns [user|null, error|null]. Rate limited per username and per address. */
function attempt_login(string $username, string $pin): array {
    $now = time();
    if (count_events('login_ip', client_ip(), IP_WINDOW) >= IP_FAILS) return [null, 'Too many wrong attempts from this connection. Try again in 15 minutes.'];
    $u = q('SELECT * FROM ags_users WHERE username = ? AND active = 1', [strtolower(trim($username))])->fetch();
    if ($u && (int)$u['locked_until'] > $now) {
        return [null, 'This username is locked after too many wrong PINs. Try again in ' . ceil(((int)$u['locked_until'] - $now) / 60) . ' min, or use Forgot PIN.'];
    }
    // dummy hash keeps the time the same for unknown usernames
    $ok = password_verify($pin, $u ? $u['pin_hash'] : '$2y$10$yb7JgmCVFu7F4.0DQJkW4OR1TqunImjD5c6nh6cbHVffH0tlXWCYa') && $u;
    $viaTemp = false;
    if (!$ok && $u && $u['temp_hash'] !== '' && (int)$u['temp_expires'] > $now && password_verify($pin, $u['temp_hash'])) $ok = $viaTemp = true;
    if (!$ok) {
        add_event('login_ip', client_ip());
        if ($u) {
            $fails = (int)$u['fails'] + 1;
            $lock = $fails >= MAX_FAILS ? $now + LOCK_SECS : 0;
            q('UPDATE ags_users SET fails = ?, locked_until = ? WHERE id = ?', [$lock ? 0 : $fails, $lock, $u['id']]);
            if ($lock) audit($u['username'], 'locked', '', $u['username'], 'too many wrong PINs');
        }
        return [null, 'Username or PIN is wrong.'];
    }
    q('UPDATE ags_users SET fails = 0, locked_until = 0, last_login = ? WHERE id = ?', [$now, $u['id']]);
    if ($viaTemp) { // temporary PIN: becomes the PIN to change, and can't be used again
        q("UPDATE ags_users SET pin_hash = temp_hash, temp_hash = '', temp_expires = 0, must_change = 1 WHERE id = ?", [$u['id']]);
        $u = q('SELECT * FROM ags_users WHERE id = ?', [$u['id']])->fetch();
    } elseif (password_needs_rehash($u['pin_hash'], PASSWORD_DEFAULT)) q('UPDATE ags_users SET pin_hash = ? WHERE id = ?', [password_hash($pin, PASSWORD_DEFAULT), $u['id']]);
    sign_in($u);
    audit($u['username'], 'sign_in');
    return [load_user((int)$u['id']), null];
}

/** Sets the person's own PIN. Clears any temporary PIN and signs out their other sessions. */
function set_pin(int $userId, string $pin): void {
    q("UPDATE ags_users SET pin_hash = ?, temp_hash = '', temp_expires = 0, pin_version = pin_version + 1, must_change = 0, fails = 0, locked_until = 0 WHERE id = ?",
      [password_hash($pin, PASSWORD_DEFAULT), $userId]);
}
/** Adds a temporary PIN. $replace = also cancel the current PIN (admin reset / new person). */
function set_temp_pin(int $userId, string $pin, int $validFor, bool $replace): void {
    $h = password_hash($pin, PASSWORD_DEFAULT);
    if ($replace) q("UPDATE ags_users SET pin_hash = ?, temp_hash = ?, temp_expires = ?, pin_version = pin_version + 1, fails = 0, locked_until = 0 WHERE id = ?",
                    [password_hash(random_bytes(16), PASSWORD_DEFAULT), $h, time() + $validFor, $userId]);
    else q('UPDATE ags_users SET temp_hash = ?, temp_expires = ? WHERE id = ?', [$h, time() + $validFor, $userId]);
}

/** Forgot PIN: always answers the same way so usernames can't be discovered. */
function request_pin_reset(string $username): void {
    $username = strtolower(trim($username));
    if (count_events('reset_ip', client_ip(), 3600) >= RESETS_PER_HOUR_IP) return;
    add_event('reset_ip', client_ip());
    $u = q('SELECT * FROM ags_users WHERE username = ? AND active = 1', [$username])->fetch();
    if (!$u || $u['email'] === '') return;
    if (count_events('reset_user', $username, 3600) >= RESETS_PER_HOUR_USER) return;
    add_event('reset_user', $username);
    $pin = temp_pin();
    [$ok, $err] = pin_email($u, $pin, 'reset');
    // the current PIN keeps working, so nobody can lock a person out by requesting resets
    if ($ok) { set_temp_pin((int)$u['id'], $pin, TEMP_PIN_RESET, false); audit($u['username'], 'pin_reset_emailed', '', $u['username'], mask_email($u['email'])); }
    else audit('system', 'pin_reset_failed', '', $u['username'], (string)$err);
}

// ---- access control -------------------------------------------------------------
// Access rows: (city '*', unit '*') = everything; (city, '*') = whole city; (city, unitId) = one property.
function user_cities(array $u): array {
    $c = [];
    foreach ($u['access'] as $a) { if ($a['city'] === '*') return CITIES; if (in_array($a['city'], CITIES, true)) $c[$a['city']] = 1; }
    return array_values(array_intersect(CITIES, array_keys($c)));
}
/** null = every property in the city; array = only these unit ids; [] = no access. */
function allowed_units(array $u, string $city): ?array {
    $ids = [];
    foreach ($u['access'] as $a) {
        if ($a['city'] === '*' || ($a['city'] === $city && $a['unit_id'] === '*')) return null;
        if ($a['city'] === $city) $ids[] = $a['unit_id'];
    }
    return $ids;
}
function access_summary(array $access, array $unitNames): string {
    $parts = [];
    foreach ($access as $a) {
        if ($a['city'] === '*') return 'All properties';
        $parts[] = $a['unit_id'] === '*' ? 'All of ' . $a['city'] : ($unitNames[$a['city'] . '/' . $a['unit_id']] ?? $a['unit_id']) . ' (' . $a['city'] . ')';
    }
    return $parts ? implode(', ', $parts) : 'No access';
}

// ---- documents ------------------------------------------------------------------
function bump_rev(string $city): void {
    if (q('UPDATE ags_revs SET rev = rev + 1 WHERE city = ?', [$city])->rowCount() === 0) q('INSERT INTO ags_revs (city, rev) VALUES (?, 1)', [$city]);
}
function get_rev(string $city): int { $r = q('SELECT rev FROM ags_revs WHERE city = ?', [$city])->fetch(); return $r ? (int)$r['rev'] : 0; }
function all_docs(string $city): array {
    $out = array_fill_keys(COLLECTIONS, []);
    foreach (q('SELECT coll, id, data, version FROM ags_docs WHERE city = ? ORDER BY coll, id', [$city]) as $r) {
        $out[$r['coll']][] = ['id' => $r['id'], 'data' => json_decode($r['data'], true), 'version' => (int)$r['version']];
    }
    return $out;
}
function get_doc(string $city, string $coll, string $id): ?array {
    $r = q('SELECT data, version FROM ags_docs WHERE city = ? AND coll = ? AND id = ?', [$city, $coll, $id])->fetch();
    return $r ? ['data' => json_decode($r['data'], true), 'version' => (int)$r['version']] : null;
}
function unit_names(): array {
    $n = [];
    foreach (q("SELECT city, id, data FROM ags_docs WHERE coll = 'units' ORDER BY city, id") as $r) { $d = json_decode($r['data'], true); $n[$r['city'] . '/' . $r['id']] = $d['name'] ?? $r['id']; }
    return $n;
}
/** Only what this person may see: other properties' bookings, expenses and calendars are left out. */
function visible_docs(array $u, string $city): array {
    $all = all_docs($city);
    $units = allowed_units($u, $city);
    if ($u['role'] !== 'admin') $all['config'] = array_values(array_filter($all['config'], fn($d) => $d['id'] !== 'sync'));
    if ($units === null) return $all;
    $keep = fn($d) => in_array((string)($d['data']['unitId'] ?? ''), $units, true);
    $all['units'] = array_values(array_filter($all['units'], fn($d) => in_array($d['id'], $units, true)));
    foreach (['bookings', 'expenses', 'icalfeeds'] as $c) $all[$c] = array_values(array_filter($all[$c], $keep));
    return $all;
}
function valid_ref(string $city, string $coll, string $id): bool {
    return in_array($city, CITIES, true) && in_array($coll, COLLECTIONS, true) && (bool)preg_match('/^[A-Za-z0-9_-]{1,160}$/', $id);
}
/** op: set | update | delete. Returns the new version (0 for delete). */
function write_doc(string $op, string $city, string $coll, string $id, $data, string $who): int {
    if (!valid_ref($city, $coll, $id)) throw new InvalidArgumentException('Bad document reference');
    $now = time();
    $cur = get_doc($city, $coll, $id);
    if ($op === 'delete') {
        q('DELETE FROM ags_docs WHERE city = ? AND coll = ? AND id = ?', [$city, $coll, $id]);
        $ver = 0;
    } else {
        if (!is_array($data) || (array_is_list($data) && $data !== [])) throw new InvalidArgumentException('Document must be an object');
        if ($op === 'update' && $cur) $data = array_merge($cur['data'] ?? [], $data);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 256 * 1024) throw new InvalidArgumentException('Document too large');
        if ($cur) {
            $ver = $cur['version'] + 1;
            q('UPDATE ags_docs SET data = ?, version = ?, updated_at = ?, updated_by = ? WHERE city = ? AND coll = ? AND id = ?', [$json, $ver, $now, $who, $city, $coll, $id]);
        } else {
            $ver = 1;
            q('INSERT INTO ags_docs (city, coll, id, data, version, updated_at, updated_by) VALUES (?, ?, ?, ?, 1, ?, ?)', [$city, $coll, $id, $json, $now, $who]);
        }
    }
    audit($who, $op, $city, "$coll/$id");
    bump_rev($city);
    return $ver;
}

function json_out($data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
