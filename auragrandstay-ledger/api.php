<?php
// JSON API for the ledger screens. Every call is checked against the person's role and property access.
declare(strict_types=1);
define('LEDGER', 1);
require __DIR__ . '/lib.php';
security_headers();

$action = (string)($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$body = [];
if ($method === 'POST') {
    $raw = (string)file_get_contents('php://input', false, null, 0, 1024 * 1024 + 1);
    if (strlen($raw) > 1024 * 1024) json_out(['error' => 'Request too large', 'code' => 'too_large'], 413);
    $body = json_decode($raw, true);
    if (!is_array($body)) json_out(['error' => 'Body must be JSON', 'code' => 'bad_request'], 400);
}

try {
    start_session();
    $u = current_user();
    if (!$u) json_out(['error' => 'Please sign in again', 'code' => 'unauthenticated'], 401);
    if ((int)$u['must_change']) json_out(['error' => 'Set a new PIN first', 'code' => 'unauthenticated'], 401);
    if ($method === 'POST' && !csrf_ok($_SERVER['HTTP_X_CSRF'] ?? null)) json_out(['error' => 'Session expired. Reload the page.', 'code' => 'unauthenticated'], 401);

    $city = (string)($_GET['city'] ?? '');
    if (!in_array($city, user_cities($u), true)) json_out(['error' => 'No access to this city', 'code' => 'permission_denied'], 403);
    $isAdmin = $u['role'] === 'admin';
    $units = allowed_units($u, $city);

    if ($action === 'rev') json_out(['rev' => get_rev($city)]);
    if ($action === 'all') json_out(['rev' => get_rev($city), 'docs' => visible_docs($u, $city)]);

    if (in_array($action, ['set', 'update', 'delete'], true) && $method === 'POST') {
        $coll = (string)($body['coll'] ?? ''); $id = (string)($body['id'] ?? '');
        if (!valid_ref($city, $coll, $id)) json_out(['error' => 'Bad document reference', 'code' => 'bad_request'], 400);
        if ($u['role'] === 'viewer') json_out(['error' => 'You have view-only access', 'code' => 'permission_denied'], 403);
        if (!$isAdmin) {
            // managers add and edit bookings and expenses, only for their own properties
            if (!in_array($coll, ['bookings', 'expenses'], true)) json_out(['error' => 'Only an admin can change properties, rates or sync settings', 'code' => 'permission_denied'], 403);
            if ($units !== null) {
                $deny = fn() => json_out(['error' => 'You can only change entries for your own properties', 'code' => 'permission_denied'], 403);
                $cur = get_doc($city, $coll, $id);
                if ($cur && !in_array((string)($cur['data']['unitId'] ?? ''), $units, true)) $deny();
                if ($action !== 'delete') {
                    $after = $action === 'update' && $cur ? array_merge($cur['data'], (array)($body['data'] ?? [])) : (array)($body['data'] ?? []);
                    if (!in_array((string)($after['unitId'] ?? ''), $units, true)) $deny();
                }
            }
        }
        $ver = write_doc($action, $city, $coll, $id, $body['data'] ?? null, $u['username']);
        json_out(['ok' => true, 'version' => $ver, 'rev' => get_rev($city)]);
    }
    json_out(['error' => 'Unknown action', 'code' => 'bad_request'], 400);
} catch (InvalidArgumentException $e) {
    json_out(['error' => $e->getMessage(), 'code' => 'bad_request'], 400);
} catch (Throwable $e) {
    error_log('ledger api: ' . $e->getMessage());
    json_out(['error' => 'Server error. Try again.', 'code' => 'server_error'], 500);
}
