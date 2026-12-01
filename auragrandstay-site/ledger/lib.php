<?php
// Shared helpers for the Aura Grand Stay ledger. Not reachable from the web (see .htaccess).
declare(strict_types=1);
if (!defined('LEDGER')) { http_response_code(404); exit; }

const CITIES      = ['Madurai', 'Chennai'];
const COLLECTIONS = ['bookings', 'units', 'expenses', 'config', 'icalfeeds'];
const ROLES       = ['owner', 'editor', 'viewer'];
const MAX_FAILS   = 5;          // wrong PINs before a person is locked out
const LOCK_SECS   = 15 * 60;    // lockout length
const IP_FAILS    = 20;         // wrong PINs from one address within IP_WINDOW
const IP_WINDOW   = 15 * 60;

function cfg(): array {
    static $c = null;
    if ($c === null) {
        $f = __DIR__ . '/config.php';
        if (!is_file($f)) { http_response_code(500); exit('Ledger is not configured yet: copy config.sample.php to config.php and fill it in.'); }
        $c = require $f;
    }
    return $c;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $d = cfg()['db'];
    if (($d['driver'] ?? 'mysql') === 'sqlite') {
        $pdo = new PDO('sqlite:' . $d['path']);
    } else {
        $pdo = new PDO("mysql:host={$d['host']};dbname={$d['name']};charset=utf8mb4", $d['user'], $d['pass']);
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    return $pdo;
}

function is_sqlite(): bool { return (cfg()['db']['driver'] ?? 'mysql') === 'sqlite'; }

function create_tables(): void {
    $pk = is_sqlite() ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $text = is_sqlite() ? 'TEXT' : 'MEDIUMTEXT';
    $eng = is_sqlite() ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
    $q = [
        "CREATE TABLE IF NOT EXISTS ags_users (id $pk, name VARCHAR(80) NOT NULL UNIQUE, pin_hash VARCHAR(255) NOT NULL,
          cities VARCHAR(100) NOT NULL, role VARCHAR(10) NOT NULL, active INT NOT NULL DEFAULT 1, fails INT NOT NULL DEFAULT 0,
          locked_until INT NOT NULL DEFAULT 0, created_at INT NOT NULL, last_login INT NOT NULL DEFAULT 0)$eng",
        "CREATE TABLE IF NOT EXISTS ags_docs (city VARCHAR(20) NOT NULL, coll VARCHAR(40) NOT NULL, id VARCHAR(160) NOT NULL,
          data $text NOT NULL, version INT NOT NULL DEFAULT 1, updated_at INT NOT NULL, updated_by VARCHAR(80) NOT NULL DEFAULT '',
          PRIMARY KEY (city, coll, id))$eng",
        "CREATE TABLE IF NOT EXISTS ags_revs (city VARCHAR(20) NOT NULL PRIMARY KEY, rev INT NOT NULL DEFAULT 0)$eng",
        "CREATE TABLE IF NOT EXISTS ags_fails (ip VARCHAR(64) NOT NULL, at INT NOT NULL)$eng",
        "CREATE TABLE IF NOT EXISTS ags_audit (id $pk, at INT NOT NULL, who VARCHAR(80) NOT NULL, action VARCHAR(20) NOT NULL,
          city VARCHAR(20) NOT NULL, coll VARCHAR(40) NOT NULL, doc VARCHAR(160) NOT NULL)$eng",
    ];
    foreach ($q as $sql) db()->exec($sql);
}

// ---- sessions & auth -------------------------------------------------------
function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('ags_ledger');
    session_set_cookie_params(['lifetime' => 0, 'path' => dirname($_SERVER['SCRIPT_NAME']) ?: '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
    session_start();
    // sign out after 12 hours idle
    if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > 12 * 3600) { $_SESSION = []; session_regenerate_id(true); }
    $_SESSION['seen'] = time();
}

function client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0'), 0, 64); }

function current_user(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $st = db()->prepare('SELECT * FROM ags_users WHERE id = ? AND active = 1');
    $st->execute([$_SESSION['uid']]);
    $u = $st->fetch();
    if (!$u) return null;
    $u['cities'] = array_values(array_filter(explode(',', $u['cities'])));
    return $u;
}

/** Returns [user|null, errorMessage|null]. Rate-limited per person and per address. */
function attempt_login(string $name, string $pin): array {
    $now = time();
    db()->prepare('DELETE FROM ags_fails WHERE at < ?')->execute([$now - IP_WINDOW]);
    $st = db()->prepare('SELECT COUNT(*) AS n FROM ags_fails WHERE ip = ?');
    $st->execute([client_ip()]);
    if ((int)$st->fetch()['n'] >= IP_FAILS) return [null, 'Too many wrong attempts from this connection. Try again in 15 minutes.'];

    $st = db()->prepare('SELECT * FROM ags_users WHERE LOWER(name) = LOWER(?) AND active = 1');
    $st->execute([trim($name)]);
    $u = $st->fetch();
    if ($u && (int)$u['locked_until'] > $now) {
        return [null, 'This name is locked after too many wrong PINs. Try again in ' . ceil(((int)$u['locked_until'] - $now) / 60) . ' min.'];
    }
    $ok = $u && password_verify($pin, $u['pin_hash']);
    if (!$ok) {
        db()->prepare('INSERT INTO ags_fails (ip, at) VALUES (?, ?)')->execute([client_ip(), $now]);
        if ($u) {
            $fails = (int)$u['fails'] + 1;
            $lock = $fails >= MAX_FAILS ? $now + LOCK_SECS : 0;
            db()->prepare('UPDATE ags_users SET fails = ?, locked_until = ? WHERE id = ?')->execute([$lock ? 0 : $fails, $lock, $u['id']]);
        } else {
            password_verify($pin, '$2y$10$yb7JgmCVFu7F4.0DQJkW4OR1TqunImjD5c6nh6cbHVffH0tlXWCYa'); // dummy hash: same time cost for unknown names
        }
        return [null, 'Name or PIN is wrong.'];
    }
    db()->prepare('UPDATE ags_users SET fails = 0, locked_until = 0, last_login = ? WHERE id = ?')->execute([$now, $u['id']]);
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
    return [$u, null];
}

function valid_pin(string $pin): bool { return (bool)preg_match('/^\d{4,8}$/', $pin); }

// ---- documents -------------------------------------------------------------
function bump_rev(string $city): void {
    $st = db()->prepare('UPDATE ags_revs SET rev = rev + 1 WHERE city = ?');
    $st->execute([$city]);
    if ($st->rowCount() === 0) db()->prepare('INSERT INTO ags_revs (city, rev) VALUES (?, 1)')->execute([$city]);
}

function get_rev(string $city): int {
    $st = db()->prepare('SELECT rev FROM ags_revs WHERE city = ?');
    $st->execute([$city]);
    $r = $st->fetch();
    return $r ? (int)$r['rev'] : 0;
}

function all_docs(string $city): array {
    $out = array_fill_keys(COLLECTIONS, []);
    $st = db()->prepare('SELECT coll, id, data, version FROM ags_docs WHERE city = ? ORDER BY coll, id');
    $st->execute([$city]);
    foreach ($st as $r) $out[$r['coll']][] = ['id' => $r['id'], 'data' => json_decode($r['data'], true), 'version' => (int)$r['version']];
    return $out;
}

function get_doc(string $city, string $coll, string $id): ?array {
    $st = db()->prepare('SELECT data, version FROM ags_docs WHERE city = ? AND coll = ? AND id = ?');
    $st->execute([$city, $coll, $id]);
    $r = $st->fetch();
    return $r ? ['data' => json_decode($r['data'], true), 'version' => (int)$r['version']] : null;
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
        db()->prepare('DELETE FROM ags_docs WHERE city = ? AND coll = ? AND id = ?')->execute([$city, $coll, $id]);
        $ver = 0;
    } else {
        if (!is_array($data) || array_is_list($data) && $data !== []) throw new InvalidArgumentException('Document must be an object');
        if ($op === 'update' && $cur) $data = array_merge($cur['data'] ?? [], $data);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 256 * 1024) throw new InvalidArgumentException('Document too large');
        if ($cur) {
            $ver = $cur['version'] + 1;
            db()->prepare('UPDATE ags_docs SET data = ?, version = ?, updated_at = ?, updated_by = ? WHERE city = ? AND coll = ? AND id = ?')
                ->execute([$json, $ver, $now, $who, $city, $coll, $id]);
        } else {
            $ver = 1;
            db()->prepare('INSERT INTO ags_docs (city, coll, id, data, version, updated_at, updated_by) VALUES (?, ?, ?, ?, 1, ?, ?)')
                ->execute([$city, $coll, $id, $json, $now, $who]);
        }
    }
    db()->prepare('INSERT INTO ags_audit (at, who, action, city, coll, doc) VALUES (?, ?, ?, ?, ?, ?)')->execute([$now, $who, $op, $city, $coll, $id]);
    bump_rev($city);
    return $ver;
}

function json_out($data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function security_headers(): void {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
}
