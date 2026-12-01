<?php
// Ledger entry point: sign in, forgot PIN, change PIN, then the ledger screens.
declare(strict_types=1);
define('LEDGER', 1);
require __DIR__ . '/lib.php';
security_headers();
start_session();

$mode = (string)($_GET['p'] ?? '');            // '' | forgot | change
$error = null; $notice = null;
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$form = (string)($_POST['form'] ?? '');

if ($post && !csrf_ok($_POST['csrf'] ?? null)) { $error = 'This page expired. Please try again.'; $post = false; }

if ($post && $form === 'logout') {
    if ($u = current_user()) audit($u['username'], 'sign_out');
    $_SESSION = []; session_regenerate_id(true);
    header('Location: ./'); exit;
}
if ($post && $form === 'login') {
    [$u, $error] = attempt_login((string)($_POST['username'] ?? ''), (string)($_POST['pin'] ?? ''));
    if ($u) { header('Location: ./'); exit; }
    usleep(300000);
}
if ($post && $form === 'forgot') {
    request_pin_reset((string)($_POST['username'] ?? ''));
    usleep(random_int(200000, 600000));
    $notice = 'If that username exists and has a WhatsApp number, a new PIN is on its way to WhatsApp. Sign in with it, then choose your own PIN. No message after a few minutes? Ask your admin to reset your PIN.';
    $mode = '';
}

$u = current_user();
if ($u && $post && $form === 'change') {
    $forced = (int)$u['must_change'] === 1;
    $cur = (string)($_POST['current'] ?? ''); $new = (string)($_POST['new'] ?? ''); $again = (string)($_POST['again'] ?? '');
    if (!password_verify($cur, $u['pin_hash'])) $error = 'Your current PIN is wrong.';
    elseif ($new !== $again) $error = 'The two new PINs do not match.';
    elseif ($p = pin_problem($new)) $error = $p;
    elseif ($new === $cur) $error = 'Choose a PIN different from the current one.';
    else {
        set_pin((int)$u['id'], $new, false);
        audit($u['username'], 'pin_changed');
        $u = load_user((int)$u['id']); sign_in($u);
        $_SESSION['flash'] = 'Your new PIN is saved.';
        header('Location: ./'); exit;
    }
    $mode = 'change';
}

// signed in with a PIN that must be changed first
if ($u && (int)$u['must_change'] === 1) $mode = 'change';

if ($u && $mode !== 'change') {
    $names = unit_names(); $cities = user_cities($u);
    $scope = [];
    foreach ($cities as $c) { $a = allowed_units($u, $c); $scope[$c] = $a === null ? 'all' : array_map(fn($id) => $names["$c/$id"] ?? $id, $a); }
    $ctx = ['name' => $u['name'], 'username' => $u['username'], 'role' => $u['role'], 'cities' => $cities, 'scope' => $scope,
            'csrf' => $_SESSION['csrf'], 'flash' => $_SESSION['flash'] ?? ''];
    unset($_SESSION['flash']);
    $tag = '<script>window.CTX = ' . json_encode($ctx, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
    echo str_replace('<!--CTX-->', $tag, (string)file_get_contents(__DIR__ . '/app.html'));
    exit;
}

$csrf = h($_SESSION['csrf']);
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title><?= $mode === 'change' ? 'Set your PIN' : ($mode === 'forgot' ? 'Forgot PIN' : 'Sign in') ?> · Aura Grand Stay Ledger</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Marcellus&family=Manrope:wght@400;500;600;700&display=swap">
<style>
:root{--night:#161a33;--night-2:#20264a;--brass:#c9973f;--brass-soft:#e8c88c;--on:#f4f1e8;--muted:#b9bdd4;--bad:#ff8a9b;--good:#7fd6a5}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;min-height:100dvh;display:grid;place-items:center;background:radial-gradient(1200px 600px at 20% -10%,#2a3170,transparent),var(--night);color:var(--on);font-family:"Manrope",system-ui,sans-serif;padding:24px max(16px,env(safe-area-inset-right,0px)) 24px max(16px,env(safe-area-inset-left,0px))}
.card{width:100%;max-width:400px;background:var(--night-2);border:1px solid #333a68;border-radius:22px;padding:32px 28px;display:grid;gap:16px}
.logo{display:flex;align-items:center;gap:10px;font-family:"Marcellus",serif;font-size:21px;letter-spacing:.04em}
.logo svg{width:30px;height:30px}
h1{font-family:"Marcellus",serif;font-weight:400;font-size:28px;margin:0}
p{margin:0;color:var(--muted);font-size:14px;line-height:1.5}
label{display:grid;gap:6px;font-size:13px;font-weight:600;color:var(--muted)}
input{font:inherit;font-size:16px;color:var(--on);background:var(--night);border:1px solid #3a4170;border-radius:12px;padding:12px 14px;width:100%}
input.pin{letter-spacing:.45em;font-size:22px;text-align:center}
input:focus-visible,button:focus-visible,a:focus-visible{outline:2px solid var(--brass);outline-offset:2px}
button{font:inherit;font-weight:700;font-size:16px;background:var(--brass);color:#1b1407;border:0;border-radius:999px;padding:13px;cursor:pointer}
.err{color:var(--bad);font-size:14px}
.ok{color:var(--good);font-size:14px;line-height:1.5}
.links{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;font-size:14px}
a{color:var(--brass-soft)}
</style>
</head>
<body>
<form class="card" method="post" action="./<?= $mode ? '?p=' . h($mode) : '' ?>" autocomplete="off">
  <div class="logo"><svg viewBox="0 0 32 32" aria-hidden="true"><path d="M16 3 L22 10 L19 10 L24 16 L20 16 L26 24 L6 24 L12 16 L8 16 L13 10 L10 10 Z" fill="#c9973f"/><rect x="5" y="25" width="22" height="3" rx="1" fill="#e8c88c"/></svg>Aura Grand Stay</div>
  <input type="hidden" name="csrf" value="<?= $csrf ?>">
<?php if ($mode === 'change' && $u): $forced = (int)$u['must_change'] === 1; ?>
  <h1><?= $forced ? 'Choose your PIN' : 'Change PIN' ?></h1>
  <p><?= $forced ? 'You signed in with a temporary PIN. Choose your own 6-digit PIN to continue.' : 'Enter your current PIN, then your new 6-digit PIN twice.' ?></p>
  <input type="hidden" name="form" value="change">
  <label for="current"><?= $forced ? 'Temporary PIN' : 'Current PIN' ?><input class="pin" id="current" name="current" type="password" inputmode="numeric" pattern="\d{4,8}" maxlength="8" required autocomplete="current-password"></label>
  <label for="new">New PIN (6 digits)<input class="pin" id="new" name="new" type="password" inputmode="numeric" pattern="\d{6}" maxlength="6" required autocomplete="new-password"></label>
  <label for="again">New PIN again<input class="pin" id="again" name="again" type="password" inputmode="numeric" pattern="\d{6}" maxlength="6" required autocomplete="new-password"></label>
  <?php if ($error): ?><div class="err" role="alert"><?= h($error) ?></div><?php endif; ?>
  <button type="submit">Save PIN</button>
  <div class="links"><?php if (!$forced): ?><a href="./">← Back to ledger</a><?php endif; ?></div>
<?php elseif ($mode === 'forgot'): ?>
  <h1>Forgot PIN</h1>
  <p>Enter your username. We'll send a new temporary PIN to the WhatsApp number on your account.</p>
  <input type="hidden" name="form" value="forgot">
  <label for="username">Username<input id="username" name="username" required maxlength="40" autocapitalize="none" spellcheck="false"></label>
  <button type="submit">Send new PIN on WhatsApp</button>
  <div class="links"><a href="./">← Back to sign in</a></div>
<?php else: ?>
  <h1>Booking ledger</h1>
  <p>Sign in with the username and PIN your admin gave you.</p>
  <input type="hidden" name="form" value="login">
  <label for="username">Username<input id="username" name="username" required maxlength="40" autocapitalize="none" spellcheck="false" value="<?= h($_POST['username'] ?? '') ?>"></label>
  <label for="pin">PIN<input class="pin" id="pin" name="pin" type="password" inputmode="numeric" pattern="\d{4,8}" maxlength="8" required autocomplete="current-password"></label>
  <?php if ($error): ?><div class="err" role="alert"><?= h($error) ?></div><?php endif; ?>
  <?php if ($notice): ?><div class="ok" role="status"><?= h($notice) ?></div><?php endif; ?>
  <button type="submit">Sign in</button>
  <div class="links"><a href="./?p=forgot">Forgot PIN?</a></div>
<?php endif; ?>
</form>
</body>
</html>
