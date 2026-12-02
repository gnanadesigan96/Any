<?php
// Admin area: people & access (RBAC), mail sync, email settings, activity. Admins only.
declare(strict_types=1);
define('LEDGER', 1);
require __DIR__ . '/lib.php';
require __DIR__ . '/mail.php';
security_headers();
start_session();
date_default_timezone_set(TZ);

$me = current_user();
if (!$me || (int)$me['must_change']) { header('Location: ./'); exit; }
if ($me['role'] !== 'admin') { http_response_code(403); exit('Only admins can open this page.'); }

$tab = in_array($_GET['tab'] ?? '', ['people', 'mail', 'email', 'activity'], true) ? $_GET['tab'] : 'people';
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
$secretFlash = $_SESSION['secret_flash'] ?? null; unset($_SESSION['secret_flash']);
$err = null;

function back(string $tab, string $msg, array $extra = []): never {
    $_SESSION['flash'] = $msg;
    header('Location: admin.php?tab=' . $tab . ($extra ? '&' . http_build_query($extra) : '')); exit;
}
function all_units(): array {
    $u = [];
    foreach (q("SELECT city, id, data FROM ags_docs WHERE coll = 'units' ORDER BY city, id") as $r) { $d = json_decode($r['data'], true); $u[] = ['city' => $r['city'], 'id' => $r['id'], 'name' => $d['name'] ?? $r['id'], 'roomId' => $d['airbnbRoomId'] ?? '', 'order' => $d['order'] ?? 0]; }
    usort($u, fn($a, $b) => [$a['city'], $a['order'], $a['name']] <=> [$b['city'], $b['order'], $b['name']]);
    return $u;
}
function active_admins(): int { return (int)q("SELECT COUNT(*) AS n FROM ags_users WHERE role = 'admin' AND active = 1")->fetch()['n']; }
/** Gives a person a temporary PIN (cancels their current one): emailed if possible, otherwise shown once to the admin. */
function issue_temp_pin(array $u, string $why): string {
    $pin = temp_pin();
    set_temp_pin((int)$u['id'], $pin, TEMP_PIN_WELCOME, true);
    [$ok, $e] = $u['email'] !== '' ? pin_email($u, $pin, $why === 'user_welcome_pin' ? 'welcome' : 'admin') : [false, 'no email address on the account'];
    audit($GLOBALS['me']['username'], $why, '', $u['username'], $ok ? 'emailed to ' . mask_email($u['email']) : 'shown to admin');
    if ($ok) return "A temporary PIN was emailed to {$u['name']} (" . mask_email($u['email']) . ').';
    $_SESSION['secret_flash'] = ['name' => $u['name'], 'username' => $u['username'], 'pin' => $pin, 'why' => $e];
    return "Temporary PIN created for {$u['name']}.";
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!csrf_ok($_POST['csrf'] ?? null)) { $err = 'This page expired. Please try again.'; }
    else {
        $a = (string)($_POST['a'] ?? '');
        try {
            // ---------- people ----------
            if ($a === 'user_save') {
                $id = (int)($_POST['id'] ?? 0);
                $name = trim((string)($_POST['name'] ?? ''));
                $username = strtolower(trim((string)($_POST['username'] ?? '')));
                $email = strtolower(trim((string)($_POST['email'] ?? '')));
                $phoneRaw = trim((string)($_POST['phone'] ?? ''));
                $phone = $phoneRaw === '' ? '' : normalize_phone($phoneRaw);
                $role = (string)($_POST['role'] ?? 'viewer');
                $scope = (string)($_POST['scope'] ?? 'some');
                if ($name === '' || mb_strlen($name) > 60) throw new InvalidArgumentException('Enter a name (up to 60 characters).');
                if (!preg_match('/^[a-z0-9._-]{3,40}$/', $username)) throw new InvalidArgumentException('Username: 3–40 lowercase letters, numbers, dots, dashes or underscores.');
                if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n<>]/', $email))) throw new InvalidArgumentException('Email address looks wrong.');
                if ($phoneRaw !== '' && $phone === '') throw new InvalidArgumentException('Phone number looks wrong. Use a 10-digit mobile number or include the country code.');
                if (!isset(ROLES[$role])) throw new InvalidArgumentException('Pick a role.');
                if (q('SELECT id FROM ags_users WHERE username = ? AND id <> ?', [$username, $id])->fetch()) throw new InvalidArgumentException('That username is taken.');
                $rows = [];
                if ($role === 'admin' || $scope === 'all') $rows[] = ['*', '*'];
                else {
                    foreach ((array)($_POST['city_all'] ?? []) as $c) if (in_array($c, CITIES, true)) $rows[] = [$c, '*'];
                    foreach ((array)($_POST['units'] ?? []) as $cu) { [$c, $uid] = array_pad(explode('/', (string)$cu, 2), 2, ''); if (in_array($c, CITIES, true) && preg_match('/^[A-Za-z0-9_-]{1,160}$/', $uid) && !in_array([$c, '*'], $rows, true)) $rows[] = [$c, $uid]; }
                    if (!$rows) throw new InvalidArgumentException('Choose at least one city or property this person can see.');
                }
                if ($id) {
                    $old = load_user($id); if (!$old) throw new InvalidArgumentException('Person not found.');
                    if ($id === (int)$me['id'] && $role !== 'admin') throw new InvalidArgumentException("You can't remove your own admin role.");
                    q('UPDATE ags_users SET name = ?, username = ?, email = ?, phone = ?, role = ? WHERE id = ?', [$name, $username, $email, $phone, $role, $id]);
                } else {
                    q('INSERT INTO ags_users (username, name, email, phone, pin_hash, role, must_change, created_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?)',
                      [$username, $name, $email, $phone, password_hash(random_bytes(16), PASSWORD_DEFAULT), $role, time()]);
                    $id = (int)db()->lastInsertId();
                }
                q('DELETE FROM ags_access WHERE user_id = ?', [$id]);
                foreach ($rows as [$c, $uid]) q('INSERT INTO ags_access (user_id, city, unit_id) VALUES (?, ?, ?)', [$id, $c, $uid]);
                q('UPDATE ags_users SET pin_version = pin_version + 1 WHERE id = ? AND id <> ?', [$id, $me['id']]); // access changed: sign them out
                audit($me['username'], empty($_POST['id']) ? 'user_created' : 'user_updated', '', $username, ROLES[$role] . ' · ' . access_summary(array_map(fn($r) => ['city' => $r[0], 'unit_id' => $r[1]], $rows), unit_names()));
                $msg = empty($_POST['id']) ? "Added $name. " . issue_temp_pin(load_user($id), 'user_welcome_pin') : "Saved $name.";
                back('people', $msg);
            }
            if (in_array($a, ['user_reset', 'user_toggle', 'user_delete'], true)) {
                $u = load_user((int)($_POST['id'] ?? 0)); if (!$u) throw new InvalidArgumentException('Person not found.');
                $self = (int)$u['id'] === (int)$me['id'];
                if ($a === 'user_reset') back('people', issue_temp_pin($u, 'pin_reset_by_admin'));
                if ($self) throw new InvalidArgumentException("You can't deactivate or remove yourself.");
                if ($u['role'] === 'admin' && (int)$u['active'] && active_admins() <= 1) throw new InvalidArgumentException('Keep at least one active admin.');
                if ($a === 'user_toggle') {
                    q('UPDATE ags_users SET active = ?, pin_version = pin_version + 1 WHERE id = ?', [(int)$u['active'] ? 0 : 1, $u['id']]);
                    audit($me['username'], (int)$u['active'] ? 'user_deactivated' : 'user_activated', '', $u['username']);
                    back('people', ((int)$u['active'] ? 'Deactivated ' : 'Activated ') . $u['name'] . '.');
                }
                q('DELETE FROM ags_access WHERE user_id = ?', [$u['id']]); q('DELETE FROM ags_users WHERE id = ?', [$u['id']]);
                audit($me['username'], 'user_deleted', '', $u['username']);
                back('people', 'Removed ' . $u['name'] . '.');
            }
            // ---------- mail ----------
            if ($a === 'mb_save') {
                $id = (int)($_POST['id'] ?? 0);
                $label = trim((string)($_POST['label'] ?? '')); $email = trim((string)($_POST['email'] ?? ''));
                $host = strtolower(trim((string)($_POST['host'] ?? 'imap.gmail.com'))); $port = (int)($_POST['port'] ?? 993);
                $pass = (string)($_POST['secret'] ?? ''); $sch = (string)($_POST['schedule'] ?? 'h3'); $time = (string)($_POST['time'] ?? '06:00');
                if ($label === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a label and a valid email address.');
                if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host) || $port < 1 || $port > 65535) throw new InvalidArgumentException('Mail server looks wrong.');
                if ($sch === 'd') { if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) throw new InvalidArgumentException('Pick a time for the daily sync.'); $sch = "d@$time"; }
                elseif (!isset(SCHEDULES[$sch])) throw new InvalidArgumentException('Pick how often to sync.');
                $enabled = isset($_POST['enabled']) ? 1 : 0;
                if ($id) {
                    q('UPDATE ags_mailboxes SET label = ?, email = ?, host = ?, port = ?, schedule = ?, enabled = ?, next_run = ? WHERE id = ?', [$label, $email, $host, $port, $sch, $enabled, next_run($sch, time()), $id]);
                    if ($pass !== '') q('UPDATE ags_mailboxes SET secret_enc = ? WHERE id = ?', [encrypt_secret(preg_replace('/\s+/', '', $pass)), $id]);
                } else {
                    if ($pass === '') throw new InvalidArgumentException('Enter the app password for this mailbox.');
                    q('INSERT INTO ags_mailboxes (label, email, host, port, secret_enc, schedule, enabled, next_run) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                      [$label, $email, $host, $port, encrypt_secret(preg_replace('/\s+/', '', $pass)), $sch, $enabled, time()]);
                }
                audit($me['username'], $id ? 'mailbox_updated' : 'mailbox_added', '', $email, schedule_label($sch));
                back('mail', "Saved mailbox $label.");
            }
            if (in_array($a, ['mb_sync', 'mb_delete'], true)) {
                $mb = q('SELECT * FROM ags_mailboxes WHERE id = ?', [(int)($_POST['id'] ?? 0)])->fetch(); if (!$mb) throw new InvalidArgumentException('Mailbox not found.');
                if ($a === 'mb_delete') { q('DELETE FROM ags_mailboxes WHERE id = ?', [$mb['id']]); q('DELETE FROM ags_mail_seen WHERE mailbox_id = ?', [$mb['id']]); q('DELETE FROM ags_mail_review WHERE mailbox_id = ?', [$mb['id']]); audit($me['username'], 'mailbox_removed', '', $mb['email']); back('mail', 'Removed ' . $mb['label'] . '.'); }
                set_time_limit(300);
                back('mail', $mb['label'] . ': ' . run_mailbox($mb));
            }
            if ($a === 'cal_sync') { set_time_limit(300); back('mail', 'Calendar links: ' . run_calendars()); }
            if ($a === 'match_save') {
                foreach (all_units() as $un) {
                    $key = 'room_' . md5($un['city'] . '/' . $un['id']);
                    if (!isset($_POST[$key])) continue;
                    $v = trim((string)$_POST[$key]);
                    $room = preg_match('#/rooms/(\d{5,25})#', $v, $m) ? $m[1] : (preg_match('/^\d{5,25}$/', $v) ? $v : '');
                    if ($v !== '' && $room === '') throw new InvalidArgumentException('For ' . $un['name'] . ', paste the Airbnb listing link (with /rooms/…) or its number.');
                    if ($room !== $un['roomId']) write_doc('update', $un['city'], 'units', $un['id'], ['airbnbRoomId' => $room], $me['username']);
                }
                back('mail', 'Listing matches saved. Press Sync now to re-check emails that needed a match.');
            }
            if ($a === 'review_dismiss') {
                $r = q('SELECT * FROM ags_mail_review WHERE id = ?', [(int)($_POST['id'] ?? 0)])->fetch();
                if ($r) { q('DELETE FROM ags_mail_review WHERE id = ?', [$r['id']]); q('UPDATE ags_mail_seen SET outcome = ? WHERE mailbox_id = ? AND msg_key = ?', ['skipped', $r['mailbox_id'], $r['msg_key']]); }
                back('mail', 'Dismissed.');
            }
            // ---------- email ----------
            if ($a === 'smtp_save') {
                $m = setting('smtp', []);
                $m['host'] = strtolower(trim((string)($_POST['host'] ?? 'smtp.gmail.com')));
                $m['port'] = (int)($_POST['port'] ?? 465);
                $m['security'] = ($_POST['security'] ?? 'ssl') === 'starttls' ? 'starttls' : 'ssl';
                $m['user'] = strtolower(trim((string)($_POST['user'] ?? '')));
                $m['from'] = $m['user'];
                $m['from_name'] = trim(str_replace(["\r", "\n"], '', (string)($_POST['from_name'] ?? 'Aura Grand Stay'))) ?: 'Aura Grand Stay';
                if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $m['host']) || $m['port'] < 1 || $m['port'] > 65535) throw new InvalidArgumentException('Mail server looks wrong.');
                if (!filter_var($m['user'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter the full email address of the sending mailbox.');
                if (($_POST['pass'] ?? '') !== '') $m['pass_enc'] = encrypt_secret(preg_replace('/\s+/', '', (string)$_POST['pass'])); // Gmail shows app passwords in groups of 4
                if (empty($m['pass_enc'])) throw new InvalidArgumentException('Enter the mailbox password.');
                set_setting('smtp', $m);
                audit($me['username'], 'email_settings', '', $m['user']);
                back('email', 'Email settings saved. Send a test to check them.');
            }
            if ($a === 'smtp_test') {
                if ($me['email'] === '') throw new InvalidArgumentException('Add your own email address under People first.');
                [$ok, $e] = send_email($me['email'], 'Test from your Aura Grand Stay ledger', "Hi {$me['name']},\n\nThis is a test. Email sending works, so Forgot PIN will email temporary PINs.\n");
                back('email', $ok ? 'Test email sent to ' . mask_email($me['email']) . '. Check the inbox (and spam).' : 'Test failed: ' . $e);
            }
            throw new InvalidArgumentException('Unknown action.');
        } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
    }
}

// ---------- page ----------
$csrf = h($_SESSION['csrf']);
$names = unit_names();
$units = all_units();
$users = q('SELECT * FROM ags_users ORDER BY active DESC, role, name')->fetchAll();
foreach ($users as &$x) $x['access'] = q('SELECT city, unit_id FROM ags_access WHERE user_id = ?', [$x['id']])->fetchAll();
unset($x);
$editId = (int)($_GET['edit'] ?? 0);
$edit = null; foreach ($users as $x) if ((int)$x['id'] === $editId) $edit = $x;
$editMb = (int)($_GET['mb'] ?? 0);
$mailboxes = q('SELECT * FROM ags_mailboxes ORDER BY id')->fetchAll();
$mbEdit = null; foreach ($mailboxes as $x) if ((int)$x['id'] === $editMb) $mbEdit = $x;
$when = fn($ts) => $ts ? date('j M Y, g:i a', (int)$ts) : '—';
$hidden = fn($a, $id = null) => '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="a" value="' . h($a) . '">' . ($id !== null ? '<input type="hidden" name="id" value="' . (int)$id . '">' : '');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title>Admin · Aura Grand Stay Ledger</title>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;600;700&family=Inter:wght@400;500;600&display=swap">
<style>
:root{--bg:#f5f7f6;--surface:#fff;--sunk:#eaefed;--line:#d5dedb;--fg:#15302b;--muted:#5b726d;--accent:#d98a14;--ink2:#1f5c52;--good:#1f8a4c;--bad:#c0392b;--warn:#b26b00}
@media (prefers-color-scheme:dark){:root{--bg:#0f1a18;--surface:#16241f;--sunk:#1c2e29;--line:#2b403a;--fg:#e3ece9;--muted:#93a9a3;--accent:#f0a83a;--ink2:#7fd0c0;--good:#4cc982;--bad:#ef6b5c;--warn:#f0b04a;color-scheme:dark}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--fg);font-family:"Inter",system-ui,sans-serif;font-size:14px;line-height:1.5}
.wrap{max-width:1100px;margin:0 auto;padding:0 max(16px,env(safe-area-inset-right,0px)) 60px max(16px,env(safe-area-inset-left,0px))}
header{background:var(--surface);border-bottom:1px solid var(--line);margin-bottom:22px}
header .wrap{display:flex;flex-wrap:wrap;gap:10px 20px;align-items:center;padding-block:14px}
.brand{font-family:"Outfit",sans-serif;font-weight:700;font-size:19px}
nav{display:flex;gap:2px;flex-wrap:wrap;width:100%}
nav a{padding:8px 12px;color:var(--muted);text-decoration:none;border-bottom:2px solid transparent;font-weight:500}
nav a.on{color:var(--fg);border-color:var(--accent)}
h2{font-family:"Outfit",sans-serif;font-weight:600;font-size:20px;margin:0 0 6px}
h3{font-family:"Outfit",sans-serif;font-weight:600;font-size:16px;margin:0}
.panel{background:var(--surface);border:1px solid var(--line);border-radius:12px;padding:18px;display:grid;gap:14px;margin-bottom:20px;min-width:0}
.tbl{overflow-x:auto;border:1px solid var(--line);border-radius:12px;background:var(--surface);margin-bottom:20px}
table{border-collapse:collapse;width:100%}
th,td{padding:9px 11px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}
th{font-size:11px;text-transform:uppercase;letter-spacing:.06em;color:var(--muted);background:var(--sunk)}
tr.off td{color:var(--muted)}
.muted{color:var(--muted)} .small{font-size:12px}
.form{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:12px}
.wide{grid-column:1/-1}
label.f{display:grid;gap:4px;font-size:12px;color:var(--muted);font-weight:600}
input,select{font:inherit;color:var(--fg);background:var(--surface);border:1px solid var(--line);border-radius:8px;padding:8px 10px;width:100%;min-width:0}
input[type=checkbox],input[type=radio]{width:auto}
.chk{display:flex;gap:8px;align-items:center;font-size:14px;color:var(--fg);font-weight:400}
button,.btn{font:inherit;font-weight:600;border:1px solid var(--line);background:var(--surface);color:var(--fg);padding:7px 12px;border-radius:8px;cursor:pointer;text-decoration:none;display:inline-block}
button.pri{background:var(--accent);border-color:var(--accent);color:#1b1407}
button.danger{color:var(--bad);border-color:var(--bad)}
.row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.inline{display:inline}
.msg{border-radius:10px;padding:10px 14px;margin-bottom:16px}
.msg.ok{background:color-mix(in srgb,var(--good) 14%,transparent)} .msg.err{background:color-mix(in srgb,var(--bad) 14%,transparent)}
.secret{border:2px dashed var(--accent);border-radius:12px;padding:14px;margin-bottom:16px;background:var(--surface)}
.secret b.pin{font-size:26px;letter-spacing:.3em;font-family:ui-monospace,monospace}
.pill{display:inline-block;padding:1px 8px;border-radius:99px;font-size:12px;background:var(--sunk)}
.pill.ok{color:var(--good)} .pill.err{color:var(--bad)}
.scope{display:grid;gap:10px;border:1px solid var(--line);border-radius:10px;padding:12px}
.scope fieldset{border:0;padding:0;margin:0;display:grid;gap:6px}
.scope legend{font-weight:600;margin-bottom:4px}
.units{display:flex;flex-wrap:wrap;gap:6px 18px;padding-left:24px}
ol.help{margin:0;padding-left:20px;display:grid;gap:4px}
:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
</style>
</head>
<body>
<header><div class="wrap">
  <span class="brand">Aura Grand Stay · Admin</span>
  <span class="muted"><?= h($me['name']) ?></span>
  <a class="btn" href="./">← Back to ledger</a>
  <nav><?php foreach (['people' => 'People & access', 'mail' => 'Mail sync', 'email' => 'Email for PINs', 'activity' => 'Activity'] as $k => $v): ?><a class="<?= $tab === $k ? 'on' : '' ?>" href="admin.php?tab=<?= $k ?>"><?= $v ?></a><?php endforeach; ?></nav>
</div></header>
<div class="wrap">
<?php if ($flash): ?><div class="msg ok" role="status"><?= h($flash) ?></div><?php endif; ?>
<?php if ($err): ?><div class="msg err" role="alert"><?= h($err) ?></div><?php endif; ?>
<?php if ($secretFlash): ?><div class="secret" role="status">
  <div>Temporary PIN for <b><?= h($secretFlash['name']) ?></b> (username <b><?= h($secretFlash['username']) ?></b>):</div>
  <b class="pin"><?= h($secretFlash['pin']) ?></b>
  <div class="small muted">Shown once, because it couldn't be emailed (<?= h($secretFlash['why']) ?>). Share it privately; it works for 7 days and they must choose their own PIN when they sign in.</div>
</div><?php endif; ?>

<?php if ($tab === 'people'): ?>
  <h2>People &amp; access</h2>
  <p class="muted">Admins see and change everything. Managers see their properties and add or edit bookings and expenses there. Viewers only look.</p>
  <div class="tbl"><table>
    <thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Can see</th><th>Email</th><th>Last sign-in</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $x): $locked = (int)$x['locked_until'] > time(); ?>
      <tr class="<?= (int)$x['active'] ? '' : 'off' ?>">
        <td><b><?= h($x['name']) ?></b><?= (int)$x['id'] === (int)$me['id'] ? ' <span class="small muted">(you)</span>' : '' ?><?= (int)$x['active'] ? '' : ' <span class="pill">inactive</span>' ?><?= $locked ? ' <span class="pill err">locked</span>' : '' ?><?= (int)$x['must_change'] ? ' <span class="pill">temporary PIN</span>' : '' ?></td>
        <td><?= h($x['username']) ?></td>
        <td><?= h(explode(' · ', ROLES[$x['role']] ?? $x['role'])[0]) ?></td>
        <td class="small"><?= h(access_summary($x['access'], $names)) ?></td>
        <td class="small"><?= $x['email'] !== '' ? h($x['email']) : '<span class="muted">none</span>' ?><?= $x['phone'] !== '' ? '<br><span class="muted">+' . h($x['phone']) . '</span>' : '' ?></td>
        <td class="small muted"><?= h($when((int)$x['last_login'])) ?></td>
        <td><div class="row">
          <a class="btn" href="admin.php?tab=people&edit=<?= (int)$x['id'] ?>#form">Edit</a>
          <form class="inline" method="post"><?= $hidden('user_reset', $x['id']) ?><button>Reset PIN</button></form>
          <?php if ((int)$x['id'] !== (int)$me['id']): ?>
          <form class="inline" method="post"><?= $hidden('user_toggle', $x['id']) ?><button><?= (int)$x['active'] ? 'Deactivate' : 'Activate' ?></button></form>
          <form class="inline" method="post" onsubmit="return this.dataset.ok==='1'||(this.dataset.ok='1',this.querySelector('button').textContent='Confirm remove',false)"><?= $hidden('user_delete', $x['id']) ?><button class="danger">Remove</button></form>
          <?php endif; ?>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>

  <?php $e = $edit; $acc = $e ? $e['access'] : []; $isAll = $e && ($e['role'] === 'admin' || in_array(['city' => '*', 'unit_id' => '*'], $acc, true));
        $hasCity = fn($c) => in_array(['city' => $c, 'unit_id' => '*'], $acc, true); $hasUnit = fn($c, $u) => in_array(['city' => $c, 'unit_id' => $u], $acc, true); ?>
  <form class="panel" method="post" id="form" autocomplete="off">
    <?= $hidden('user_save', $e['id'] ?? 0) ?>
    <h3><?= $e ? 'Edit ' . h($e['name']) : 'Add a person' ?></h3>
    <div class="form">
      <label class="f">Full name<input name="name" required maxlength="60" value="<?= h($e['name'] ?? '') ?>"></label>
      <label class="f">Username (for signing in)<input name="username" required maxlength="40" pattern="[a-z0-9._\-]{3,40}" autocapitalize="none" spellcheck="false" value="<?= h($e['username'] ?? '') ?>"></label>
      <label class="f">Email (for PINs)<input name="email" type="email" value="<?= h($e['email'] ?? '') ?>"></label>
      <label class="f">Phone (optional)<input name="phone" inputmode="tel" placeholder="98765 43210" value="<?= h($e ? ($e['phone'] ? '+' . $e['phone'] : '') : '') ?>"></label>
      <label class="f">Role<select name="role" id="role"><?php foreach (ROLES as $k => $v): ?><option value="<?= $k ?>"<?= ($e['role'] ?? 'manager') === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
      <div class="wide scope" id="scope">
        <label class="chk"><input type="radio" name="scope" value="all"<?= $isAll ? ' checked' : '' ?>> All properties in every city</label>
        <label class="chk"><input type="radio" name="scope" value="some"<?= $isAll ? '' : ' checked' ?>> Only these cities or properties:</label>
        <?php foreach (CITIES as $c): ?>
          <fieldset><legend><label class="chk"><input type="checkbox" name="city_all[]" value="<?= h($c) ?>"<?= $hasCity($c) ? ' checked' : '' ?>> All of <?= h($c) ?></label></legend>
          <div class="units"><?php $n = 0; foreach ($units as $un) if ($un['city'] === $c): $n++; ?>
            <label class="chk"><input type="checkbox" name="units[]" value="<?= h($c . '/' . $un['id']) ?>"<?= $hasUnit($c, $un['id']) ? ' checked' : '' ?>> <?= h($un['name']) ?></label>
          <?php endif; if (!$n): ?><span class="small muted">No properties yet. Add them in the ledger under Units &amp; channels.</span><?php endif; ?></div></fieldset>
        <?php endforeach; ?>
        <span class="small muted">Admins always see everything.</span>
      </div>
    </div>
    <div class="row"><button class="pri" type="submit"><?= $e ? 'Save changes' : 'Add person' ?></button><?php if ($e): ?><a class="btn" href="admin.php?tab=people">Cancel</a><?php endif; ?>
      <span class="small muted"><?= $e ? 'Changing role or access signs them out once.' : 'They get a temporary PIN by email (or it is shown to you) and must choose their own PIN at first sign-in.' ?></span></div>
  </form>

<?php elseif ($tab === 'mail'): ?>
  <h2>Mail sync</h2>
  <p class="muted">The ledger reads Airbnb booking, cancellation and payout emails from these mailboxes on the schedule you set, and updates bookings, amounts, the Airbnb fee and the 5% tax automatically.</p>
  <div class="tbl"><table>
    <thead><tr><th>Mailbox</th><th>Schedule</th><th>Last sync</th><th>Next</th><th></th></tr></thead>
    <tbody>
    <?php if (!$mailboxes): ?><tr><td colspan="5" class="muted">No mailboxes yet. Add one below.</td></tr><?php endif; ?>
    <?php foreach ($mailboxes as $mb): ?>
      <tr class="<?= (int)$mb['enabled'] ? '' : 'off' ?>">
        <td><b><?= h($mb['label']) ?></b><br><span class="small muted"><?= h($mb['email']) ?> · <?= h($mb['host']) ?></span></td>
        <td><?= h(schedule_label($mb['schedule'])) ?><?= (int)$mb['enabled'] ? '' : ' <span class="pill">paused</span>' ?></td>
        <td class="small"><?php if ($mb['last_run']): ?><span class="pill <?= $mb['last_status'] === 'ok' ? 'ok' : 'err' ?>"><?= $mb['last_status'] === 'ok' ? 'OK' : 'Problem' ?></span> <?= h($when((int)$mb['last_run'])) ?><br><span class="muted"><?= h($mb['last_summary']) ?></span><?php else: ?><span class="muted">Not yet</span><?php endif; ?></td>
        <td class="small muted"><?= (int)$mb['enabled'] ? h($when((int)$mb['next_run'])) : '—' ?></td>
        <td><div class="row">
          <form class="inline" method="post"><?= $hidden('mb_sync', $mb['id']) ?><button class="pri">Sync now</button></form>
          <a class="btn" href="admin.php?tab=mail&mb=<?= (int)$mb['id'] ?>#mbform">Edit</a>
          <form class="inline" method="post" onsubmit="return this.dataset.ok==='1'||(this.dataset.ok='1',this.querySelector('button').textContent='Confirm remove',false)"><?= $hidden('mb_delete', $mb['id']) ?><button class="danger">Remove</button></form>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>

  <?php $m = $mbEdit; $sch = $m['schedule'] ?? 'h3'; $isDaily = str_starts_with($sch, 'd@'); ?>
  <form class="panel" method="post" id="mbform" autocomplete="off">
    <?= $hidden('mb_save', $m['id'] ?? 0) ?>
    <h3><?= $m ? 'Edit ' . h($m['label']) : 'Add a mailbox' ?></h3>
    <div class="form">
      <label class="f">Label<input name="label" required maxlength="80" placeholder="Aura Grand Stay Gmail" value="<?= h($m['label'] ?? '') ?>"></label>
      <label class="f">Email address<input name="email" type="email" required value="<?= h($m['email'] ?? '') ?>"></label>
      <label class="f"><?= $m ? 'App password (leave empty to keep)' : 'App password' ?><input name="secret" type="password" autocomplete="new-password" <?= $m ? '' : 'required' ?>></label>
      <label class="f">Mail server<input name="host" value="<?= h($m['host'] ?? 'imap.gmail.com') ?>"></label>
      <label class="f">Port<input name="port" type="number" value="<?= (int)($m['port'] ?? 993) ?>"></label>
      <label class="f">Sync<select name="schedule"><?php foreach (SCHEDULES as $k => $v): ?><option value="<?= $k ?>"<?= ($isDaily ? 'd' : $sch) === $k ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
      <label class="f">Daily time (if once a day)<input name="time" type="time" value="<?= h($isDaily ? substr($sch, 2) : '06:00') ?>"></label>
      <label class="chk"><input type="checkbox" name="enabled"<?= !$m || (int)$m['enabled'] ? ' checked' : '' ?>> Sync on schedule</label>
    </div>
    <div class="row"><button class="pri" type="submit">Save mailbox</button><?php if ($m): ?><a class="btn" href="admin.php?tab=mail">Cancel</a><?php endif; ?></div>
    <details><summary class="small">How to get a Gmail app password</summary><ol class="help small">
      <li>Turn on 2-Step Verification for that Google account (myaccount.google.com → Security).</li>
      <li>Open myaccount.google.com/apppasswords, create one named “Ledger”, and paste the 16 letters here.</li>
      <li>The ledger only reads Airbnb and Booking.com emails. It never sends, deletes or changes mail. You can revoke the app password at any time.</li>
    </ol></details>
  </form>

  <form class="panel" method="post">
    <?= $hidden('match_save') ?>
    <h3>Match Airbnb listings to properties</h3>
    <p class="small muted">Paste each property's Airbnb listing link (it contains /rooms/ and a number) so emails land on the right property.</p>
    <div class="form"><?php foreach ($units as $un): ?>
      <label class="f"><?= h($un['name']) ?> · <?= h($un['city']) ?><input name="room_<?= md5($un['city'] . '/' . $un['id']) ?>" placeholder="https://www.airbnb.co.in/rooms/…" value="<?= h($un['roomId']) ?>"></label>
    <?php endforeach; ?></div>
    <div class="row"><button class="pri" type="submit">Save matches</button></div>
  </form>

  <?php $rev = q('SELECT r.*, m.label FROM ags_mail_review r LEFT JOIN ags_mailboxes m ON m.id = r.mailbox_id ORDER BY r.at DESC LIMIT 50')->fetchAll(); ?>
  <div class="panel"><h3>Emails that need a look (<?= count($rev) ?>)</h3>
    <?php if (!$rev): ?><span class="small muted">Nothing to review.</span><?php else: ?>
    <div class="tbl" style="margin:0"><table><thead><tr><th>Email</th><th>Why</th><th></th></tr></thead><tbody>
    <?php foreach ($rev as $r): ?><tr><td><b><?= h($r['subject']) ?></b><br><span class="small muted"><?= h($r['label'] ?? '') ?> · <?= h($when((int)$r['at'])) ?></span></td><td class="small"><?= h($r['reason']) ?></td>
      <td><form class="inline" method="post"><?= $hidden('review_dismiss', $r['id']) ?><button>Dismiss</button></form></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
  </div>

  <form class="panel" method="post"><?= $hidden('cal_sync') ?>
    <h3>Calendar links</h3>
    <p class="small muted">Booking.com and Airbnb calendar links (added in the ledger under Live sync) refresh every 3 hours. Last refresh: <?= h($when((int)setting('calendars_last_run', 0))) ?>.</p>
    <div class="row"><button>Refresh calendars now</button></div>
  </form>

<?php elseif ($tab === 'email'): $m = setting('smtp', []); ?>
  <h2>Email for PINs</h2>
  <p class="muted">Temporary PINs (Forgot PIN, new people, resets) are emailed from this mailbox. Status:
    <?= mail_ready() ? '<span class="pill ok">Ready</span>' : '<span class="pill err">Not set up</span>: until then, temporary PINs are shown to you to pass on.' ?></p>
  <form class="panel" method="post" autocomplete="off">
    <?= $hidden('smtp_save') ?>
    <div class="form">
      <label class="f">Sending mailbox (email address)<input name="user" type="email" placeholder="auragrandstay@gmail.com" value="<?= h($m['user'] ?? 'auragrandstay@gmail.com') ?>" required></label>
      <label class="f"><?= empty($m['pass_enc']) ? 'Google app password (16 letters)' : 'App password (saved; leave empty to keep)' ?><input name="pass" type="password" autocomplete="new-password"></label>
      <label class="f">Sender name<input name="from_name" value="<?= h($m['from_name'] ?? 'Aura Grand Stay') ?>"></label>
      <label class="f">Mail server (SMTP)<input name="host" value="<?= h($m['host'] ?? 'smtp.gmail.com') ?>"></label>
      <label class="f">Port<input name="port" type="number" value="<?= (int)($m['port'] ?? 465) ?>"></label>
      <label class="f">Security<select name="security"><option value="ssl"<?= ($m['security'] ?? 'ssl') === 'ssl' ? ' selected' : '' ?>>SSL (port 465)</option><option value="starttls"<?= ($m['security'] ?? '') === 'starttls' ? ' selected' : '' ?>>STARTTLS (port 587)</option></select></label>
    </div>
    <div class="row"><button class="pri" type="submit">Save</button></div>
  </form>
  <form class="panel" method="post"><?= $hidden('smtp_test') ?><h3>Test</h3><p class="small muted">Sends a test email to you (<?= h($me['email'] !== '' ? $me['email'] : 'add your email under People') ?>).</p><div class="row"><button>Send test email</button></div></form>
  <div class="panel"><h3>Send PIN emails from your Gmail (free, 5 minutes)</h3><ol class="help">
    <li>Sign in to <b>auragrandstay@gmail.com</b> and turn on <b>2-Step Verification</b> (myaccount.google.com → Security).</li>
    <li>Open <b>myaccount.google.com/apppasswords</b>, create an app password named <b>Ledger PIN email</b>, and copy the 16 letters.</li>
    <li>Paste it above (the Gmail address, <b>smtp.gmail.com</b>, port <b>465</b> and SSL are already filled in). Save, then send a test email.</li>
  </ol><p class="small muted">Free. Gmail allows about 500 emails a day, far more than PIN emails need. Revoke the app password at any time to stop it.
  To use an address on your own domain later (e.g. no-reply@auragrandstay.in from a Hostinger mailbox), change these fields to that mailbox and smtp.hostinger.com.</p></div>

<?php else: $log = q('SELECT * FROM ags_audit ORDER BY id DESC LIMIT 300')->fetchAll(); ?>
  <h2>Activity</h2>
  <p class="muted">The latest 300 sign-ins, changes and syncs.</p>
  <div class="tbl"><table><thead><tr><th>When</th><th>Who</th><th>What</th><th>City</th><th>Item</th><th>Details</th></tr></thead><tbody>
  <?php foreach ($log as $l): ?><tr><td class="small muted"><?= h($when((int)$l['at'])) ?></td><td><?= h($l['who']) ?></td><td><?= h(str_replace('_', ' ', $l['action'])) ?></td><td><?= h($l['city']) ?></td><td class="small"><?= h($l['target']) ?></td><td class="small muted"><?= h($l['detail']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
</div>
<script>
// admins always have full access: hide the property picker for them
(() => { const r = document.getElementById('role'), s = document.getElementById('scope'); if(!r || !s) return;
  const f = () => { s.style.display = r.value === 'admin' ? 'none' : ''; }; r.addEventListener('change', f); f(); })();
</script>
</body>
</html>
