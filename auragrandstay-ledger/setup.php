<?php
// One-time setup: creates the tables and the first admin, and imports data exported from the claude.ai ledger.
// Delete this file from the server once you have signed in.
declare(strict_types=1);
define('LEDGER', 1);
require __DIR__ . '/lib.php';
security_headers();

$msg = []; $err = null; $done = false; $hasUsers = false;
try {
    secret_key();
    create_tables();
    $hasUsers = (int)q('SELECT COUNT(*) AS n FROM ags_users')->fetch()['n'] > 0;
} catch (RuntimeException $t) {
    $err = 'config.php needs a secret_key. Paste this line into config.php, replacing the old secret_key: \'secret_key\' => \'' . base64_encode(random_bytes(32)) . '\',';
} catch (Throwable $t) {
    $err = 'Could not reach the database. Check the db settings in config.php. (' . $t->getMessage() . ')';
}

if (!$err && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $key = (string)(cfg()['setup_key'] ?? '');
    if (strlen($key) < 16 || str_starts_with($key, 'CHANGE-ME') || !hash_equals($key, (string)($_POST['setup_key'] ?? ''))) {
        $err = 'Setup key is wrong. It is the setup_key value in config.php (change it from the sample first).';
    } else {
        if (!$hasUsers) {
            $name = trim((string)($_POST['name'] ?? '')); $username = strtolower(trim((string)($_POST['username'] ?? '')));
            $phone = normalize_phone((string)($_POST['phone'] ?? '')); $pin = (string)($_POST['pin'] ?? '');
            $email = strtolower(trim((string)($_POST['email'] ?? '')));
            if ($name === '' || !preg_match('/^[a-z0-9._-]{3,40}$/', $username)) $err = 'Enter your name and a username (3–40 lowercase letters or numbers).';
            elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) $err = 'Enter your email address (used for Forgot PIN).';
            elseif ($p = pin_problem($pin)) $err = $p;
            elseif ($pin !== (string)($_POST['pin2'] ?? '')) $err = 'The two PINs do not match.';
            else {
                q('INSERT INTO ags_users (username, name, email, phone, pin_hash, must_change, role, created_at) VALUES (?, ?, ?, ?, ?, 0, ?, ?)',
                  [$username, $name, $email, $phone, password_hash($pin, PASSWORD_DEFAULT), 'admin', time()]);
                q('INSERT INTO ags_access (user_id, city, unit_id) VALUES (?, ?, ?)', [(int)db()->lastInsertId(), '*', '*']);
                audit($username, 'admin_created_by_setup');
                $msg[] = "Admin account created: $username."; $hasUsers = true;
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
                    if (!isset($d['id'], $d['data']) || !is_array($d['data'])) continue;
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
<style>body{font-family:system-ui,sans-serif;max-width:600px;margin:40px auto;padding:0 16px;color:#1d2030;line-height:1.5}
label{display:grid;gap:4px;margin:12px 0;font-weight:600;font-size:14px}input{font:inherit;padding:9px;border:1px solid #ccc;border-radius:8px}
button{font:inherit;font-weight:700;background:#c9973f;border:0;border-radius:999px;padding:11px 20px;cursor:pointer}
.err{color:#a8233a;word-break:break-all}.ok{color:#1f8a4c}fieldset{border:1px solid #ddd;border-radius:10px;margin:16px 0}</style></head>
<body>
<h1>Aura Grand Stay ledger · setup</h1>
<?php foreach ($msg as $m): ?><p class="ok"><?= h($m) ?></p><?php endforeach; ?>
<?php if ($err): ?><p class="err"><?= h($err) ?></p><?php endif; ?>
<?php if ($done): ?>
  <p><b>Setup is complete.</b> Delete <code>setup.php</code> from the server now (Hostinger File Manager), then <a href="./">sign in</a>.</p>
<?php elseif (!$err || ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'): ?>
<form method="post" enctype="multipart/form-data" autocomplete="off">
  <label>Setup key (from config.php)<input name="setup_key" type="password" required></label>
  <?php if (!$hasUsers): ?>
  <fieldset><legend>First admin (that's you)</legend>
    <label>Full name<input name="name" required maxlength="60"></label>
    <label>Username<input name="username" required maxlength="40" pattern="[a-z0-9._\-]{3,40}" autocapitalize="none"></label>
    <label>Email (for Forgot PIN)<input name="email" type="email" required></label>
    <label>Phone (optional)<input name="phone" inputmode="tel" placeholder="98765 43210"></label>
    <label>PIN (6 digits)<input name="pin" type="password" inputmode="numeric" pattern="\d{6}" maxlength="6" required></label>
    <label>PIN again<input name="pin2" type="password" inputmode="numeric" pattern="\d{6}" maxlength="6" required></label>
  </fieldset>
  <?php else: ?><p>The admin account already exists. You can still import data below.</p><?php endif; ?>
  <fieldset><legend>Import existing ledger data (optional)</legend>
    <label>Madurai data (madurai-ledger.json)<input type="file" name="data_madurai" accept=".json,application/json"></label>
    <label>Chennai data (chennai-ledger.json)<input type="file" name="data_chennai" accept=".json,application/json"></label>
  </fieldset>
  <button type="submit">Set up ledger</button>
</form>
<?php endif; ?>
</body></html>
