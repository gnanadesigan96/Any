<?php
// JSON API for the ledger app (signed-in people) and for the daily booking sync (secret token).
declare(strict_types=1);
define('LEDGER', 1);
require __DIR__ . '/lib.php';
security_headers();

$action = (string)($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$body = [];
if ($method === 'POST') {
    $raw = file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024 + 1);
    if (strlen((string)$raw) > 2 * 1024 * 1024) json_out(['error' => 'Request too large', 'code' => 'too_large'], 413);
    $body = json_decode((string)$raw, true);
    if (!is_array($body)) json_out(['error' => 'Body must be JSON', 'code' => 'bad_request'], 400);
}

try {
    // ---- daily sync: authenticated by a long secret token, never by a session ----
    if (str_starts_with($action, 'sync_')) {
        $token = (string)(cfg()['sync_token'] ?? '');
        $given = preg_replace('/^Bearer\s+/i', '', (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if (strlen($token) < 32 || !hash_equals($token, (string)$given)) json_out(['error' => 'Not allowed', 'code' => 'unauthenticated'], 401);
        $city = (string)($_GET['city'] ?? '');
        if (!in_array($city, CITIES, true)) json_out(['error' => 'Unknown city', 'code' => 'bad_request'], 400);
        if ($action === 'sync_export' && $method === 'GET') json_out(['rev' => get_rev($city), 'docs' => all_docs($city)]);
        if ($action === 'sync_write' && $method === 'POST') {
            $writes = $body['writes'] ?? null;
            if (!is_array($writes) || count($writes) > 500) json_out(['error' => 'writes must be a list of up to 500', 'code' => 'bad_request'], 400);
            db()->beginTransaction();
            $done = [];
            foreach ($writes as $w) {
                $op = (string)($w['op'] ?? '');
                if (!in_array($op, ['set', 'update', 'delete'], true)) throw new InvalidArgumentException('Bad op');
                $done[] = ['coll' => $w['coll'] ?? '', 'id' => $w['id'] ?? '', 'version' => write_doc($op, $city, (string)($w['coll'] ?? ''), (string)($w['id'] ?? ''), $w['data'] ?? null, 'daily sync')];
            }
            db()->commit();
            json_out(['ok' => true, 'results' => $done, 'rev' => get_rev($city)]);
        }
        json_out(['error' => 'Unknown action', 'code' => 'bad_request'], 400);
    }

    // ---- signed-in people ----
    start_session();
    $u = current_user();
    if (!$u) json_out(['error' => 'Please sign in again', 'code' => 'unauthenticated'], 401);
    if ($method === 'POST' && !hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_SERVER['HTTP_X_CSRF'] ?? ''))) {
        json_out(['error' => 'Session expired. Reload the page.', 'code' => 'unauthenticated'], 401);
    }
    $isOwner = $u['role'] === 'owner';
    $canEdit = $isOwner || $u['role'] === 'editor';

    // people management (owner only)
    if (in_array($action, ['users', 'user_save', 'user_delete', 'audit'], true)) {
        if (!$isOwner) json_out(['error' => 'Only the owner can manage people', 'code' => 'permission_denied'], 403);
        if ($action === 'users') {
            $rows = db()->query('SELECT id, name, cities, role, active, locked_until, last_login, created_at FROM ags_users ORDER BY role, name')->fetchAll();
            foreach ($rows as &$r) { $r['cities'] = array_values(array_filter(explode(',', $r['cities']))); $r['me'] = (int)$r['id'] === (int)$u['id']; }
            json_out(['users' => $rows]);
        }
        if ($action === 'audit') {
            $st = db()->query('SELECT at, who, action, city, coll, doc FROM ags_audit ORDER BY id DESC LIMIT 200');
            json_out(['audit' => $st->fetchAll()]);
        }
        if ($action === 'user_save' && $method === 'POST') {
            $name = trim((string)($body['name'] ?? ''));
            $cities = array_values(array_intersect(CITIES, (array)($body['cities'] ?? [])));
            $role = (string)($body['role'] ?? 'editor');
            $pin = (string)($body['pin'] ?? '');
            $id = (int)($body['id'] ?? 0);
            if ($name === '' || mb_strlen($name) > 60) json_out(['error' => 'Enter a name up to 60 characters', 'code' => 'bad_request'], 400);
            if (!$cities) json_out(['error' => 'Pick at least one city', 'code' => 'bad_request'], 400);
            if (!in_array($role, ROLES, true)) json_out(['error' => 'Bad role', 'code' => 'bad_request'], 400);
            if ($id === (int)$u['id'] && $role !== 'owner') json_out(['error' => "You can't remove your own owner access", 'code' => 'bad_request'], 400);
            if ($pin !== '' && !valid_pin($pin)) json_out(['error' => 'PIN must be 4 to 8 digits', 'code' => 'bad_request'], 400);
            $st = db()->prepare('SELECT id FROM ags_users WHERE LOWER(name) = LOWER(?) AND id <> ?');
            $st->execute([$name, $id]);
            if ($st->fetch()) json_out(['error' => 'Someone already has that name', 'code' => 'bad_request'], 400);
            if ($id) {
                db()->prepare('UPDATE ags_users SET name = ?, cities = ?, role = ?, active = 1, fails = 0, locked_until = 0 WHERE id = ?')->execute([$name, implode(',', $cities), $role, $id]);
                if ($pin !== '') db()->prepare('UPDATE ags_users SET pin_hash = ? WHERE id = ?')->execute([password_hash($pin, PASSWORD_DEFAULT), $id]);
            } else {
                if ($pin === '') json_out(['error' => 'Set a PIN for the new person', 'code' => 'bad_request'], 400);
                db()->prepare('INSERT INTO ags_users (name, pin_hash, cities, role, active, created_at) VALUES (?, ?, ?, ?, 1, ?)')
                    ->execute([$name, password_hash($pin, PASSWORD_DEFAULT), implode(',', $cities), $role, time()]);
            }
            json_out(['ok' => true]);
        }
        if ($action === 'user_delete' && $method === 'POST') {
            $id = (int)($body['id'] ?? 0);
            if ($id === (int)$u['id']) json_out(['error' => "You can't remove yourself", 'code' => 'bad_request'], 400);
            db()->prepare('DELETE FROM ags_users WHERE id = ?')->execute([$id]);
            json_out(['ok' => true]);
        }
        json_out(['error' => 'Unknown action', 'code' => 'bad_request'], 400);
    }

    // ledger data, scoped to the cities this person may see
    $city = (string)($_GET['city'] ?? '');
    if (!in_array($city, $u['cities'], true)) json_out(['error' => 'No access to this city', 'code' => 'permission_denied'], 403);

    if ($action === 'rev') json_out(['rev' => get_rev($city)]);
    if ($action === 'all') json_out(['rev' => get_rev($city), 'docs' => all_docs($city)]);
    if (in_array($action, ['set', 'update', 'delete'], true) && $method === 'POST') {
        if (!$canEdit) json_out(['error' => 'You have view-only access', 'code' => 'permission_denied'], 403);
        $coll = (string)($body['coll'] ?? ''); $id = (string)($body['id'] ?? '');
        if (!valid_ref($city, $coll, $id)) json_out(['error' => 'Bad document reference', 'code' => 'bad_request'], 400);
        if ($coll === 'config' && !$isOwner && $id !== 'sync') json_out(['error' => 'Only the owner can change rates', 'code' => 'permission_denied'], 403);
        $ver = write_doc($action, $city, $coll, $id, $body['data'] ?? null, $u['name']);
        json_out(['ok' => true, 'version' => $ver, 'rev' => get_rev($city)]);
    }
    json_out(['error' => 'Unknown action', 'code' => 'bad_request'], 400);
} catch (InvalidArgumentException $e) {
    if (db()->inTransaction()) db()->rollBack();
    json_out(['error' => $e->getMessage(), 'code' => 'bad_request'], 400);
} catch (Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    error_log('ledger api: ' . $e->getMessage());
    json_out(['error' => 'Server error. Try again.', 'code' => 'server_error'], 500);
}
