<?php
// Ledger entry point: shows the sign-in page, or the ledger app for a signed-in person.
declare(strict_types=1);
define('LEDGER', 1);
require __DIR__ . '/lib.php';
security_headers();
start_session();

$error = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $form = (string)($_POST['form'] ?? '');
    if ($form === 'logout') {
        if (hash_equals((string)($_SESSION['csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) { $_SESSION = []; session_regenerate_id(true); }
        header('Location: ./'); exit;
    }
    if ($form === 'login') {
        [$u, $error] = attempt_login((string)($_POST['name'] ?? ''), (string)($_POST['pin'] ?? ''));
        if ($u) { header('Location: ./'); exit; }
        usleep(400000);
    }
}

$u = current_user();
if ($u) {
    $ctx = ['name' => $u['name'], 'role' => $u['role'], 'cities' => $u['cities'], 'csrf' => $_SESSION['csrf'] ?? ''];
    $html = file_get_contents(__DIR__ . '/app.html');
    $tag = '<script>window.CTX = ' . json_encode($ctx, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
    echo str_replace('<!--CTX-->', $tag, $html);
    exit;
}
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title>Sign in · Aura Grand Stay Ledger</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Marcellus&family=Manrope:wght@400;500;600;700&display=swap">
<style>
:root{--night:#161a33;--night-2:#20264a;--brass:#c9973f;--brass-soft:#e8c88c;--on:#f4f1e8;--muted:#b9bdd4;--bad:#ff8a9b}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;min-height:100dvh;display:grid;place-items:center;background:radial-gradient(1200px 600px at 20% -10%,#2a3170,transparent),var(--night);color:var(--on);font-family:"Manrope",system-ui,sans-serif;padding:24px max(16px,env(safe-area-inset-right,0px)) 24px max(16px,env(safe-area-inset-left,0px))}
.card{width:100%;max-width:380px;background:var(--night-2);border:1px solid #333a68;border-radius:22px;padding:32px 28px;display:grid;gap:18px}
.logo{display:flex;align-items:center;gap:10px;font-family:"Marcellus",serif;font-size:22px;letter-spacing:.04em}
.logo svg{width:30px;height:30px}
h1{font-family:"Marcellus",serif;font-weight:400;font-size:28px;margin:0}
p{margin:0;color:var(--muted);font-size:14px;line-height:1.5}
label{display:grid;gap:6px;font-size:13px;font-weight:600;color:var(--muted)}
input{font:inherit;font-size:16px;color:var(--on);background:var(--night);border:1px solid #3a4170;border-radius:12px;padding:12px 14px;width:100%}
input#pin{letter-spacing:.5em;font-size:22px;text-align:center}
input:focus-visible,button:focus-visible{outline:2px solid var(--brass);outline-offset:2px}
button{font:inherit;font-weight:700;font-size:16px;background:var(--brass);color:#1b1407;border:0;border-radius:999px;padding:13px;cursor:pointer}
.err{color:var(--bad);font-size:14px;min-height:20px}
a{color:var(--brass-soft)}
</style>
</head>
<body>
<form class="card" method="post" autocomplete="off">
  <div class="logo"><svg viewBox="0 0 32 32" aria-hidden="true"><path d="M16 3 L22 10 L19 10 L24 16 L20 16 L26 24 L6 24 L12 16 L8 16 L13 10 L10 10 Z" fill="#c9973f"/><rect x="5" y="25" width="22" height="3" rx="1" fill="#e8c88c"/></svg>Aura Grand Stay</div>
  <h1>Booking ledger</h1>
  <p>Sign in with the name and PIN the owner gave you.</p>
  <input type="hidden" name="form" value="login">
  <label for="name">Your name<input id="name" name="name" required maxlength="60" autocapitalize="words" value="<?= $e($_POST['name'] ?? '') ?>"></label>
  <label for="pin">PIN<input id="pin" name="pin" required inputmode="numeric" pattern="\d{4,8}" maxlength="8" type="password" autocomplete="current-password"></label>
  <div class="err" role="alert"><?= $e($error ?? '') ?></div>
  <button type="submit">Open ledger</button>
  <p><a href="../">← Back to auragrandstay.in</a></p>
</form>
</body>
</html>
