<?php
// Ledger tests: php auragrandstay-ledger/tests/run_tests.php   (uses a throwaway SQLite database)
declare(strict_types=1);
define('LEDGER', 1);
$tmp = sys_get_temp_dir() . '/ags-test-' . getmypid();
@mkdir($tmp);
file_put_contents("$tmp/config.php", "<?php return ['db'=>['driver'=>'sqlite','path'=>'$tmp/t.sqlite'],'secret_key'=>'" . base64_encode(random_bytes(32)) . "','setup_key'=>'x'];");
putenv("LEDGER_CONFIG=$tmp/config.php");
require __DIR__ . '/../lib.php';
require __DIR__ . '/../mail.php';
date_default_timezone_set(TZ);
create_tables();

$fail = 0; $n = 0;
function ok($cond, string $what): void { global $fail, $n; $n++; if (!$cond) { $fail++; echo "FAIL: $what\n"; } }
function eq($a, $b, string $what): void { ok($a === $b, $what . ' (got ' . var_export($a, true) . ', want ' . var_export($b, true) . ')'); }
$fx = fn($f) => file_get_contents(__DIR__ . "/fixtures/$f.eml");

// ---- PIN rules
eq(pin_problem('123456') !== null, true, 'sequential PIN rejected');
eq(pin_problem('111111') !== null, true, 'repeated PIN rejected');
eq(pin_problem('12345') !== null, true, '5-digit PIN rejected');
eq(pin_problem('583920'), null, 'good PIN accepted');
eq(pin_problem(temp_pin()), null, 'temporary PINs are valid');
eq(normalize_phone('90039 23602'), '919003923602', 'Indian mobile gets 91');
eq(normalize_phone('+91 88700-66121'), '918870066121', 'formatted number');
eq(normalize_phone('123'), '', 'bad number rejected');
eq(decrypt_secret(encrypt_secret('app pass 123')), 'app pass 123', 'secrets round-trip');

// ---- email reading
$m = parse_message($fx('airbnb-confirmed'));
eq($m['subject'], 'Reservation confirmed - Asha Kumar arrives Dec 28', 'encoded subject decoded');
$e = read_booking_email($m);
eq($e['type'], 'airbnb_confirmed', 'confirmation recognised');
eq($e['guest'], 'Asha Kumar', 'guest name');
eq($e['code'], 'HMTEST0001', 'confirmation code');
eq($e['roomId'], '1718807427353606488', 'listing id');
eq($e['checkIn'], '2026-12-28', 'check-in date');
eq($e['checkOut'], '2027-01-01', 'check-out crosses new year');
eq($e['guests'], 4, 'adults + children, infants not counted');
eq($e['roomFee'], 15400.0, 'room fee (₹ survives quoted-printable)');
eq($e['cleaning'], 100.0, 'cleaning fee');
eq($e['discount'], 525.0, 'discount');
eq($e['fee'], 2323.88, 'host service fee');
$c = read_booking_email(parse_message($fx('airbnb-cancelled')));
eq([$c['type'], $c['code']], ['airbnb_cancelled', 'HMTEST0001'], 'cancellation recognised');
$p = read_booking_email(parse_message($fx('airbnb-payout')));
eq($p['type'], 'airbnb_payout', 'payout recognised');
eq($p['items'][0] ?? null, ['code' => 'HMTEST0002', 'guest' => 'Ravi Shankar', 'roomId' => '1718807427353606488', 'checkIn' => '2026-11-15', 'checkOut' => '2026-11-16', 'earn' => 3042.0, 'tax' => 180.0], 'payout details');
eq(read_booking_email(parse_message($fx('unrelated')))['type'], 'ignore', 'review reminder ignored');
eq(read_booking_email(parse_message($fx('booking-com')))['type'], 'review', 'Booking.com email flagged for review');

// ---- applying to the ledger
write_doc('set', 'Madurai', 'config', 'main', ['tds' => ['Airbnb' => 5]], 't');
write_doc('set', 'Madurai', 'units', 'u-1', ['name' => 'Madurai House I'], 't');
write_doc('set', 'Madurai', 'units', 'u-2', ['name' => 'Madurai House II'], 't');
write_doc('set', 'Chennai', 'units', 'u-c', ['name' => 'Chennai Apartment'], 't');
eq(apply_email($e, 't')[0], 'unmatched', 'unmatched listing goes to review');
write_doc('update', 'Madurai', 'units', 'u-1', ['airbnbRoomId' => '1718807427353606488'], 't');
eq(apply_email($e, 't')[0], 'done', 'confirmation applied once listing matched');
$b = get_doc('Madurai', 'bookings', 'airbnb-HMTEST0001')['data'];
eq([$b['unitId'], (float)$b['total'], (float)$b['commissionAmt'], (float)$b['taxWithheld'], $b['guests']], ['u-1', 14975.0, 2323.88, 748.75, '4'], 'booking amounts: total after discount, fee, 5% tax');
write_doc('update', 'Madurai', 'bookings', 'airbnb-HMTEST0001', ['total' => 20000, 'amountSource' => 'manual'], 't');
apply_email($e, 't');
eq(get_doc('Madurai', 'bookings', 'airbnb-HMTEST0001')['data']['total'], 20000, 'manual amount never overwritten');
apply_email($c, 't');
eq(get_doc('Madurai', 'bookings', 'airbnb-HMTEST0001')['data']['status'], 'Cancelled', 'cancellation applied');
apply_email($e, 't');
eq(get_doc('Madurai', 'bookings', 'airbnb-HMTEST0001')['data']['status'], 'Cancelled', 'a later re-read does not revive a cancelled booking');
apply_email($p, 't');
$pb = get_doc('Madurai', 'bookings', 'airbnb-HMTEST0002')['data'];
eq([(float)$pb['total'], (float)$pb['taxWithheld'], round($pb['total'] - $pb['commissionAmt'], 2)], [3600.0, 180.0, 3042.0], 'booking created from payout email');

// ---- whole mailbox run from raw emails, and nothing processed twice
q('INSERT INTO ags_mailboxes (label, email, host, port, secret_enc, schedule) VALUES (?, ?, ?, ?, ?, ?)', ['Test', 't@example.com', 'imap.example.com', 993, encrypt_secret('x'), 'h3']);
$mb = q('SELECT * FROM ags_mailboxes')->fetch();
$sum = run_mailbox($mb, [$fx('unrelated'), $fx('booking-com'), $fx('airbnb-payout')]);
ok(str_contains($sum, '3 new emails read'), "mailbox run summary: $sum");
$sum2 = run_mailbox(q('SELECT * FROM ags_mailboxes')->fetch(), [$fx('unrelated'), $fx('airbnb-payout')]);
ok(str_contains($sum2, '0 new emails read'), "second run skips processed emails: $sum2");
eq((int)q('SELECT COUNT(*) AS n FROM ags_mail_review')->fetch()['n'], 1, 'Booking.com email listed for review');
$mbAfter = q('SELECT * FROM ags_mailboxes')->fetch();
ok((int)$mbAfter['next_run'] - (int)$mbAfter['last_run'] === 3 * 3600, 'next run in 3 hours');
$d = next_run('d@06:00', strtotime('2026-12-01 07:00:00 Asia/Kolkata'));
eq((new DateTime('@' . $d))->setTimezone(new DateTimeZone(TZ))->format('Y-m-d H:i'), '2026-12-02 06:00', 'daily schedule rolls to tomorrow');

// ---- calendar links
$ics = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20261201\r\nDTEND;VALUE=DATE:20261203\r\nUID:a@x\r\nSUMMARY:Reserved\r\nDESCRIPTION:Reservation URL: https://www.airbnb.com/hosting/reservations/details/HMABC12345\\nPhone Number (Last 4 Digits): 4321\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nDTSTART;VALUE=DATE:20261205\r\nDTEND;VALUE=DATE:20261206\r\nUID:b@x\r\nSUMMARY:Airbnb (Not available)\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$ev = ics_events($ics, ['id' => 'f1', 'channel' => 'Airbnb']);
eq([count($ev), $ev[0]['ref'] ?? '', $ev[0]['phoneLast4'] ?? ''], [1, 'HMABC12345', '4321'], 'calendar: reservations kept, blocks skipped');

// ---- access control
$mk = function (string $role, array $rows) { q('INSERT INTO ags_users (username, name, pin_hash, role, created_at) VALUES (?, ?, ?, ?, ?)', ['u' . random_int(1, 1000000000), 'X', 'h', $role, time()]);
    $id = (int)db()->lastInsertId(); foreach ($rows as [$c, $u]) q('INSERT INTO ags_access (user_id, city, unit_id) VALUES (?, ?, ?)', [$id, $c, $u]); return load_user($id); };
write_doc('set', 'Madurai', 'bookings', 'bk-u2', ['unitId' => 'u-2', 'guest' => 'Other'], 't');
write_doc('set', 'Madurai', 'config', 'sync', ['feeds' => []], 't');
$all = $mk('viewer', [['*', '*']]);
$city = $mk('manager', [['Madurai', '*']]);
$one = $mk('manager', [['Madurai', 'u-1']]);
eq(user_cities($all), ['Madurai', 'Chennai'], 'view-all sees both cities');
eq(user_cities($one), ['Madurai'], 'property manager sees only that city');
eq(allowed_units($city, 'Madurai'), null, 'city manager: whole city');
$v = visible_docs($one, 'Madurai');
eq(array_column($v['units'], 'id'), ['u-1'], 'property manager sees only their property');
eq(in_array('bk-u2', array_column($v['bookings'], 'id'), true), false, "other property's bookings hidden");
eq(in_array('sync', array_column($v['config'], 'id'), true), false, 'sync settings hidden from non-admins');
eq(count(visible_docs($all, 'Madurai')['bookings']), 3, 'view-all sees every booking');

echo $fail ? "\n$fail of $n checks FAILED\n" : "All $n checks passed\n";
array_map('unlink', glob("$tmp/*")); @rmdir($tmp);
exit($fail ? 1 : 0);
