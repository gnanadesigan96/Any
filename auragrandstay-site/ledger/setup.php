<?php
// One-time setup: creates the tables and the owner account, and imports ledger data exported from claude.ai.
// Delete this file from the server once setup is done.
declare(strict_types=1);
define('LEDGER', 1);
require __DIR__ . '/lib.php';
security_headers();

$msg = []; $err = null; $done = false;
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
try {
    create_tables();
    $hasUsers = (int)db()->query('SELECT COUNT(*) AS n FROM ags_users')->fetch()['n'] > 0;
} catch (Throwable $t) {
    $hasUsers = false; $err = 'Could not reach the database. Check the db settings in config.php. (' . $t->getMessage() . ')';
}

if (!$err && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $key = (string)(cfg()['setup_key'] ?? '');
    if (strlen($key) < 16 || !hash_equals($key, (string)($_POST['setup_key'] ?? ''))) {
        $err = 'Setup key is wrong. It is the setup_key value in config.php.';
    } else {
        if (!$hasUsers) {
            $name = trim((string)($_POST['name'] ?? '')); $pin = (string)($_POST['pin'] ?? '');
            if ($name === '' || !valid_pin($pin) || $pin !== (string)($_POST['pin2'] ?? '')) {
                $err = 'Enter your name and the same 4–8 digit PIN twice.';
            } else {
                db()->prepare('INSERT INTO ags_users (name, pin_hash, cities, role, active, created_at) VALUES (?, ?, ?, ?, 1, ?)')
                    ->execute([$name, password_hash($pin, PASSWORD_DEFAULT), implode(',', CITIES), 'owner', time()]);
                $msg[] = "Owner account created for $name.";
                $hasUsers = true;
            }
        }
        if (!$err) {
            foreach (CITIES as $city) {
                $f = $_FILES['data_' . strtolower($city)] ?? null;
                if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                $json = json_decode((string)file_get_contents($f['tmp_name']), true);
                if (!is_array($json)) { $err = "The $city file is not valid ledger data."; break; }
                $n = 0;
                db()->beginTransaction();
                foreach (COLLECTIONS as $coll) foreach (($json[$coll] ?? []) as $d) {
                    if (!isset($d['id'], $d['data'])) continue;
                    write_doc('set', $city, $coll, (string)$d['id'], $d['data'], 'import'); $n++;
                }
                db()->commit();
                $msg[] = "Imported $n records into $city.";
            }
            if (!$err) $done = true;
        }
    }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>Ledger setup</title>
<style>body{font-family:system-ui,sans-serif;max-width:560px;margin:40px auto;padding:0 16px;color:#1d2030;line-height:1.5}
label{display:grid;gap:4px;margin:12px 0;font-weight:600;font-size:14px}input{font:inherit;padding:9px;border:1px solid #ccc;border-radius:8px}
button{font:inherit;font-weight:700;background:#c9973f;border:0;border-radius:999px;padding:11px 20px;cursor:pointer}
.err{color:#a8233a}.ok{color:#1f8a4c}fieldset{border:1px solid #ddd;border-radius:10px;margin:16px 0}</style></head>
<body>
<h1>Aura Grand Stay ledger · setup</h1>
<?php foreach ($msg as $m): ?><p class="ok"><?= $e($m) ?></p><?php endforeach; ?>
<?php if ($err): ?><p class="err"><?= $e($err) ?></p><?php endif; ?>
<?php if ($done): ?>
  <p><b>Setup is complete.</b> Now delete <code>setup.php</code> from the server (Hostinger File Manager), then open the <a href="./">ledger</a> and sign in.</p>
<?php else: ?>
<form method="post" enctype="multipart/form-data">
  <label>Setup key (from config.php)<input name="setup_key" type="password" required></label>
  <?php if (!$hasUsers): ?>
  <fieldset><legend>Owner account (that's you)</legend>
    <label>Your name<input name="name" required maxlength="60"></label>
    <label>PIN (4–8 digits)<input name="pin" type="password" inputmode="numeric" pattern="\d{4,8}" required></label>
    <label>PIN again<input name="pin2" type="password" inputmode="numeric" pattern="\d{4,8}" required></label>
  </fieldset>
  <?php else: ?><p>The owner account already exists. You can still import data below.</p><?php endif; ?>
  <fieldset><legend>Import existing ledger data (optional)</legend>
    <label>Madurai data file (madurai-ledger.json)<input type="file" name="data_madurai" accept=".json,application/json"></label>
    <label>Chennai data file (chennai-ledger.json)<input type="file" name="data_chennai" accept=".json,application/json"></label>
  </fieldset>
  <button type="submit">Set up ledger</button>
</form>
<?php endif; ?>
</body></html>
