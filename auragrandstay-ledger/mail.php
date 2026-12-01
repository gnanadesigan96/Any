<?php
// Mail sync: reads Airbnb booking emails from the mailboxes an admin added and updates the ledger.
// Also refreshes calendar (iCal) links. Used by cron.php and by "Sync now" in admin.php.
declare(strict_types=1);
if (!defined('LEDGER')) { http_response_code(404); exit; }

const SCHEDULES = ['h1' => 'Every hour', 'h3' => 'Every 3 hours', 'h6' => 'Every 6 hours', 'h12' => 'Every 12 hours', 'd' => 'Once a day at…'];
const TZ = 'Asia/Kolkata';
const MAX_MESSAGES_PER_RUN = 150;

// ---- minimal IMAP client over TLS (no PHP imap extension needed) --------------
final class ImapClient {
    private $s; private int $tag = 0;
    public function __construct(string $host, int $port, int $timeout = 25, bool $tls = true) {
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
        $this->s = @stream_socket_client(($tls ? 'ssl://' : 'tcp://') . "$host:$port", $en, $es, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->s) throw new RuntimeException("Could not connect to $host:$port ($es)");
        stream_set_timeout($this->s, $timeout);
        if (!str_starts_with($this->line(), '* OK')) throw new RuntimeException('Mail server did not greet');
    }
    private function line(): string {
        $l = fgets($this->s);
        if ($l === false) throw new RuntimeException('Mail server closed the connection or timed out');
        return $l;
    }
    private function bytes(int $n): string {
        $b = '';
        while (strlen($b) < $n) { $c = fread($this->s, $n - strlen($b)); if ($c === false || $c === '') throw new RuntimeException('Mail download stopped'); $b .= $c; }
        return $b;
    }
    /** Runs a command; returns untagged responses as [text, literals[]]. */
    public function cmd(string $c, bool $secret = false): array {
        $t = 'A' . (++$this->tag);
        fwrite($this->s, "$t $c\r\n");
        $out = [];
        while (true) {
            $l = $this->line(); $lits = [];
            while (preg_match('/\{(\d+)\}\r\n$/', $l, $m)) { $lits[] = $this->bytes((int)$m[1]); $l .= $this->line(); }
            if (str_starts_with($l, "$t ")) {
                if (!preg_match('/^' . $t . ' OK/i', $l)) throw new RuntimeException($secret ? 'Sign-in to the mailbox was refused. Check the email and app password.' : 'Mail server said: ' . trim(substr($l, strlen($t) + 1)));
                return $out;
            }
            $out[] = [$l, $lits];
        }
    }
    public static function quote(string $s): string { return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $s) . '"'; }
    public function login(string $user, string $pass): void {
        if (preg_match('/[\r\n]/', $user . $pass)) throw new RuntimeException('Bad characters in email or password');
        $this->cmd('LOGIN ' . self::quote($user) . ' ' . self::quote($pass), true);
    }
    public function select(string $box): bool { try { $this->cmd('EXAMINE ' . self::quote($box)); return true; } catch (RuntimeException $e) { return false; } }
    /** @return int[] UIDs */
    public function search(string $criteria): array {
        $ids = [];
        foreach ($this->cmd('UID SEARCH ' . $criteria) as [$l]) if (preg_match('/^\* SEARCH(.*)$/i', trim($l), $m)) foreach (preg_split('/\s+/', trim($m[1])) as $x) if ($x !== '') $ids[] = (int)$x;
        return $ids;
    }
    public function fetch(int $uid): string {
        foreach ($this->cmd("UID FETCH $uid BODY.PEEK[]") as [$l, $lits]) if ($lits) return $lits[0];
        return '';
    }
    public function logout(): void { try { $this->cmd('LOGOUT'); } catch (Throwable $e) {} @fclose($this->s); }
}

// ---- MIME decoding ------------------------------------------------------------
function mime_header(string $raw, string $name): string {
    if (preg_match('/^' . preg_quote($name, '/') . ':[ \t]*(.*(?:\r?\n[ \t].*)*)/mi', $raw, $m)) {
        $v = preg_replace('/\r?\n[ \t]+/', ' ', $m[1]);
        if (!str_contains($v, '=?')) return trim($v);  // plain (possibly UTF-8) header: nothing to decode
        $d = @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        return trim($d !== false ? $d : $v);
    }
    return '';
}
function mime_decode_part(string $headers, string $body): string {
    $enc = strtolower(mime_header($headers, 'Content-Transfer-Encoding'));
    if ($enc === 'base64') $body = (string)base64_decode(preg_replace('/\s+/', '', $body));
    elseif ($enc === 'quoted-printable') $body = quoted_printable_decode($body);
    $ct = mime_header($headers, 'Content-Type');
    $cs = preg_match('/charset="?([\w-]+)"?/i', $ct, $m) ? strtoupper($m[1]) : 'UTF-8';
    if ($cs !== 'UTF-8' && $cs !== 'US-ASCII') { $c = @mb_convert_encoding($body, 'UTF-8', $cs); if ($c !== false) $body = $c; }
    return $body;
}
/** Returns ['text' => best plain text, 'html' => html or ''] */
function mime_text(string $raw, int $depth = 0): array {
    $split = preg_split('/\r?\n\r?\n/', $raw, 2);
    $headers = $split[0]; $body = $split[1] ?? '';
    $ct = mime_header($headers, 'Content-Type');
    if ($depth < 6 && stripos($ct, 'multipart/') === 0 && preg_match('/boundary="?([^";]+)"?/i', $ct, $m)) {
        $text = ''; $html = '';
        foreach (preg_split('/\r?\n--' . preg_quote($m[1], '/') . '(?:--)?[ \t]*(?:\r?\n|$)/', "\n" . $body) as $part) {
            if (trim($part) === '') continue;
            $r = mime_text($part, $depth + 1);
            if ($text === '' && $r['text'] !== '') $text = $r['text'];
            if ($html === '' && $r['html'] !== '') $html = $r['html'];
        }
        return ['text' => $text, 'html' => $html];
    }
    $decoded = mime_decode_part($headers, $body);
    if (stripos($ct, 'text/html') === 0) return ['text' => '', 'html' => $decoded];
    if ($ct === '' || stripos($ct, 'text/plain') === 0) return ['text' => $decoded, 'html' => ''];
    return ['text' => '', 'html' => ''];
}
function html_to_text(string $html): string {
    $html = preg_replace('#<(script|style)[^>]*>.*?</\1>#si', '', $html);
    $html = preg_replace('#<(br|/p|/div|/tr|/h\d|/li|/td)[^>]*>#i', "\n", $html);
    return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}
function parse_message(string $raw): array {
    $hdr = preg_split('/\r?\n\r?\n/', $raw, 2)[0];
    $parts = mime_text($raw);
    $text = $parts['text'] !== '' ? $parts['text'] : html_to_text($parts['html']);
    $text = str_replace("\r", '', $text);
    $mid = mime_header($hdr, 'Message-ID');
    $date = strtotime(mime_header($hdr, 'Date')) ?: time();
    return ['key' => substr(hash('sha256', $mid !== '' ? $mid : $raw), 0, 40), 'subject' => mime_header($hdr, 'Subject'),
            'from' => strtolower(mime_header($hdr, 'From')), 'date' => $date, 'text' => $text];
}

// ---- Airbnb email readers -------------------------------------------------------
function money(string $s): float { return (float)str_replace(',', '', $s); }
function month_num(string $m): int { $i = array_search(strtolower(substr($m, 0, 3)), ['jan','feb','mar','apr','may','jun','jul','aug','sep','oct','nov','dec'], true); return $i === false ? 0 : $i + 1; }
/** Month + day with no year: pick the year nearest to the email date (a January stay booked in December is next year). */
function infer_date(string $mon, string $day, int $emailTs): ?string {
    $m = month_num($mon); if (!$m) return null;
    $y = (int)(new DateTime('@' . $emailTs))->setTimezone(new DateTimeZone(TZ))->format('Y');
    $best = null;
    foreach ([$y - 1, $y, $y + 1] as $cy) {
        if (!checkdate($m, (int)$day, $cy)) continue;
        $ts = (new DateTime(sprintf('%04d-%02d-%02d', $cy, $m, (int)$day), new DateTimeZone(TZ)))->getTimestamp();
        $diff = $ts - $emailTs; if ($diff < -40 * 86400) continue; // stays are rarely confirmed long after they start
        if ($best === null || abs($diff) < abs($best[1])) $best = [sprintf('%04d-%02d-%02d', $cy, $m, (int)$day), $diff];
    }
    return $best[0] ?? null;
}

/** Recognises one email. Returns ['type' => ..., ...] or ['type' => 'ignore']. */
function read_booking_email(array $m): array {
    $s = $m['subject']; $t = $m['text']; $from = $m['from'];
    if (str_contains($from, 'airbnb')) {
        if (preg_match('/^Reservation confirmed\s*[-–]\s*(.+?)\s+arrives\b/iu', $s, $g)) {
            $r = ['type' => 'airbnb_confirmed', 'guest' => trim($g[1])];
            if (preg_match('/CONFIRMATION CODE\s+([A-Z0-9]{8,12})\b/', $t, $x) || preg_match('#reservations/details/([A-Z0-9]{8,12})#', $t, $x)) $r['code'] = $x[1];
            if (preg_match('#airbnb\.[a-z.]+/rooms/(\d{5,25})#i', $t, $x)) $r['roomId'] = $x[1];
            if (preg_match('/Check-?in\s+Check-?out\s+\w{3},?\s+([A-Za-z]{3})\w*\s+(\d{1,2})\s+\w{3},?\s+([A-Za-z]{3})\w*\s+(\d{1,2})/i', $t, $x)) {
                $r['checkIn'] = infer_date($x[1], $x[2], $m['date']);
                $r['checkOut'] = $r['checkIn'] ? infer_date($x[3], $x[4], strtotime($r['checkIn'])) : null;
            }
            if (preg_match('/GUESTS\s+([^\n]+)/', $t, $x)) {
                $n = 0; preg_match_all('/(\d+)\s+(adults?|child(?:ren)?)/i', $x[1], $gg); foreach ($gg[1] as $v) $n += (int)$v;
                if ($n) $r['guests'] = $n;
            }
            $pay = ($p = stripos($t, 'HOST PAYOUT')) !== false ? substr($t, $p) : '';
            if (preg_match('/(\d+)\s+nights?\s+room fee\s+₹\s*([\d,]+(?:\.\d+)?)/iu', $pay, $x)) { $r['nights'] = (int)$x[1]; $r['roomFee'] = money($x[2]); }
            $r['cleaning'] = preg_match('/Cleaning fee\s+₹\s*([\d,]+(?:\.\d+)?)/iu', $pay, $x) ? money($x[1]) : 0.0;
            if (preg_match('/Host service fee\s*\(([\d.]+)%\)\s+-₹\s*([\d,]+(?:\.\d+)?)/iu', $pay, $x)) { $r['feePct'] = (float)$x[1]; $r['fee'] = money($x[2]); }
            if (preg_match('/income tax withheld\s*\(([\d.]+)%\)\s+-₹\s*([\d,]+(?:\.\d+)?)/iu', $pay, $x)) $r['tax'] = money($x[2]);
            $disc = 0.0;
            if (preg_match_all('/^(.+?)\s+-₹\s*([\d,]+(?:\.\d+)?)\s*$/mu', $pay, $dd, PREG_SET_ORDER)) foreach ($dd as $d) {
                if (!preg_match('/service fee|tax/i', $d[1])) $disc += money($d[2]);
            }
            $r['discount'] = $disc;
            return $r;
        }
        if (preg_match('/^Cancell?ed:?\s*Reservation\s+([A-Z0-9]{8,12})\b/i', $s, $g)) return ['type' => 'airbnb_cancelled', 'code' => $g[1]];
        if (preg_match('/payout of\s+(?:₹|Rs\.?|INR)?\s*[\d,]+(?:\.\d+)?/iu', $s)) {
            $items = [];
            $lines = array_values(array_filter(array_map('trim', explode("\n", $t)), fn($l) => $l !== ''));
            for ($i = 0; $i + 3 < count($lines); $i++) {
                if (!preg_match('/^(.+?)\s+(-?)₹\s*([\d,]+(?:\.\d+)?)\s*INR$/u', $lines[$i], $a)) continue;
                if (!preg_match('#^(Home|Tax Withholding[^•]*)\s*•\s*(\d{2})/(\d{2})/(\d{4})\s*-\s*(\d{2})/(\d{2})/(\d{4})#u', $lines[$i + 1], $b)) continue;
                if (!preg_match('/\((\d{5,25})\)\s*$/', $lines[$i + 2], $c) || !preg_match('/^([A-Z0-9]{8,12})$/', $lines[$i + 3], $d)) continue;
                $code = $d[1];
                $items[$code] ??= ['code' => $code, 'guest' => trim($a[1]), 'roomId' => $c[1],
                    'checkIn' => "$b[4]-$b[2]-$b[3]", 'checkOut' => "$b[7]-$b[5]-$b[6]", 'earn' => 0.0, 'tax' => 0.0];
                if (stripos($b[1], 'Tax') === 0) $items[$code]['tax'] += money($a[3]); else $items[$code]['earn'] += ($a[2] === '-' ? -1 : 1) * money($a[3]);
                $i += 3;
            }
            return ['type' => 'airbnb_payout', 'items' => array_values($items)];
        }
        return ['type' => 'ignore'];
    }
    if (str_contains($from, 'booking.com')) {
        if (preg_match('/new (booking|reservation)|cancell|modif/i', $s)) return ['type' => 'review', 'reason' => 'Booking.com email: add the Booking.com calendar link under Mail sync → Calendar links to bring in these dates automatically.'];
        return ['type' => 'ignore'];
    }
    return ['type' => 'ignore'];
}

// ---- writing to the ledger -----------------------------------------------------
function find_unit_by_room(string $roomId): ?array {
    foreach (q("SELECT city, id, data FROM ags_docs WHERE coll = 'units'") as $r) {
        $d = json_decode($r['data'], true);
        if ((string)($d['airbnbRoomId'] ?? '') === $roomId) return ['city' => $r['city'], 'unitId' => $r['id'], 'data' => $d];
    }
    return null;
}
function find_booking(string $ref): ?array {
    foreach (q("SELECT city, id, data, version FROM ags_docs WHERE coll = 'bookings' AND id = ?", ['airbnb-' . $ref]) as $r) {
        return ['city' => $r['city'], 'id' => $r['id'], 'data' => json_decode($r['data'], true)];
    }
    return null;
}
function status_for(string $in, string $out): string {
    $today = (new DateTime('now', new DateTimeZone(TZ)))->format('Y-m-d');
    return $out <= $today ? 'Checked-out' : ($in <= $today ? 'Checked-in' : 'Confirmed');
}
function tds_pct(string $city, string $channel): float {
    $c = get_doc($city, 'config', 'main');
    return isset($c['data']['tds'][$channel]) ? (float)$c['data']['tds'][$channel] : ($channel === 'Airbnb' ? 5.0 : 0.0);
}
/** Returns outcome: done | unmatched | skipped, with a reason for review. */
function apply_email(array $e, string $who): array {
    $now = gmdate('c');
    if ($e['type'] === 'airbnb_confirmed') {
        if (empty($e['code']) || empty($e['checkIn']) || empty($e['checkOut'])) return ['unmatched', 'Airbnb confirmation, but the code or dates could not be read'];
        $existing = find_booking($e['code']);
        $unit = !empty($e['roomId']) ? find_unit_by_room($e['roomId']) : null;
        if (!$unit && !$existing) return ['unmatched', 'No property is matched to Airbnb listing ' . ($e['roomId'] ?? '?') . '. Match it under Mail sync, then sync again.'];
        $city = $existing['city'] ?? $unit['city'];
        $total = round(($e['roomFee'] ?? 0) + ($e['cleaning'] ?? 0) - ($e['discount'] ?? 0), 2);
        $fee = $e['fee'] ?? 0.0;
        $tax = $e['tax'] ?? round($total * tds_pct($city, 'Airbnb') / 100, 2);
        $d = ['guest' => $e['guest'], 'channel' => 'Airbnb', 'ref' => $e['code'], 'checkIn' => $e['checkIn'], 'checkOut' => $e['checkOut'],
              'link' => 'https://www.airbnb.co.in/hosting/reservations/details/' . $e['code'], 'syncedAt' => $now, 'source' => 'email'];
        if (!empty($e['guests'])) $d['guests'] = (string)$e['guests'];
        $cur = $existing['data'] ?? [];
        if (($cur['amountSource'] ?? '') !== 'manual' && $total > 0) {
            $d += ['total' => $total, 'commissionAmt' => $fee, 'taxWithheld' => $tax, 'paid' => $total, 'amountSource' => 'email', 'needsDetails' => false,
                   'notes' => sprintf('Payout ₹%s after Airbnb fee and %s%% income tax withheld.', number_format($total - $fee - $tax, 2), rtrim(rtrim(number_format(tds_pct($city, 'Airbnb'), 1), '0'), '.'))];
        }
        if (($cur['status'] ?? '') !== 'Cancelled') $d['status'] = status_for($e['checkIn'], $e['checkOut']);
        if (!$existing) { $d['unitId'] = $unit['unitId']; $d['createdAt'] = $now; }
        write_doc($existing ? 'update' : 'set', $city, 'bookings', 'airbnb-' . $e['code'], $d, $who);
        return ['done', ''];
    }
    if ($e['type'] === 'airbnb_cancelled') {
        $b = find_booking($e['code']);
        if (!$b) return ['unmatched', "Cancellation for {$e['code']}, but that booking isn't in the ledger yet"];
        if (($b['data']['status'] ?? '') !== 'Cancelled') write_doc('update', $b['city'], 'bookings', $b['id'], ['status' => 'Cancelled', 'syncedAt' => $now, 'notes' => trim(($b['data']['notes'] ?? '') . ' Cancelled (Airbnb email).')], $who);
        return ['done', ''];
    }
    if ($e['type'] === 'airbnb_payout') {
        $miss = [];
        foreach ($e['items'] as $it) {
            $b = find_booking($it['code']);
            if ($b) {
                if (($b['data']['amountSource'] ?? '') !== 'manual' && $it['tax'] > 0 && abs((float)($b['data']['taxWithheld'] ?? -1) - $it['tax']) > 0.009) {
                    write_doc('update', $b['city'], 'bookings', $b['id'], ['taxWithheld' => $it['tax'], 'syncedAt' => $now], $who);
                }
                continue;
            }
            $unit = find_unit_by_room($it['roomId']);
            if (!$unit) { $miss[] = $it['code']; continue; }
            $feeRate = 0.155; $total = round($it['earn'] / (1 - $feeRate), 2);
            write_doc('set', $unit['city'], 'bookings', 'airbnb-' . $it['code'], [
                'guest' => $it['guest'], 'channel' => 'Airbnb', 'ref' => $it['code'], 'unitId' => $unit['unitId'], 'checkIn' => $it['checkIn'], 'checkOut' => $it['checkOut'],
                'total' => $total, 'commissionAmt' => round($total - $it['earn'], 2), 'taxWithheld' => $it['tax'], 'paid' => $total,
                'status' => status_for($it['checkIn'], $it['checkOut']), 'amountSource' => 'email', 'needsDetails' => false, 'source' => 'email',
                'link' => 'https://www.airbnb.co.in/hosting/reservations/details/' . $it['code'],
                'notes' => sprintf('From Airbnb payout email: payout ₹%s. Room total estimated from a 15.5%% fee.', number_format($it['earn'] - $it['tax'], 2)),
                'createdAt' => $now, 'syncedAt' => $now], $who);
        }
        return $miss ? ['unmatched', 'Payout lists ' . implode(', ', $miss) . ' for a listing not matched to a property'] : ['done', ''];
    }
    if ($e['type'] === 'review') return ['unmatched', $e['reason']];
    return ['skipped', ''];
}

/** Moves email bookings along Confirmed → Checked-in → Checked-out as dates pass. */
function advance_statuses(): int {
    $n = 0;
    foreach (q("SELECT city, id, data FROM ags_docs WHERE coll = 'bookings'") as $r) {
        $d = json_decode($r['data'], true);
        if (!in_array($d['status'] ?? '', ['Confirmed', 'Checked-in'], true) || empty($d['checkIn']) || empty($d['checkOut'])) continue;
        $s = status_for($d['checkIn'], $d['checkOut']);
        if ($s !== $d['status']) { write_doc('update', $r['city'], 'bookings', $r['id'], ['status' => $s], 'daily sync'); $n++; }
    }
    return $n;
}

// ---- schedules -----------------------------------------------------------------
function next_run(string $schedule, int $from): int {
    if (preg_match('/^h(\d+)$/', $schedule, $m)) return $from + (int)$m[1] * 3600;
    if (preg_match('/^d@(\d{2}):(\d{2})$/', $schedule, $m)) {
        $t = new DateTime('@' . $from); $t->setTimezone(new DateTimeZone(TZ)); $t->setTime((int)$m[1], (int)$m[2]);
        if ($t->getTimestamp() <= $from) $t->modify('+1 day');
        return $t->getTimestamp();
    }
    return $from + 3 * 3600;
}
function schedule_label(string $s): string {
    return preg_match('/^d@(\d{2}:\d{2})$/', $s, $m) ? 'Daily at ' . $m[1] : (SCHEDULES[$s] ?? $s);
}

// ---- running one mailbox ---------------------------------------------------------
/** $messages: optional list of raw emails (tests). Returns summary text; updates the mailbox row. */
function run_mailbox(array $mb, ?array $messages = null): string {
    $stats = ['read' => 0, 'done' => 0, 'unmatched' => 0, 'skipped' => 0];
    $status = 'ok';
    try {
        if ($messages === null) {
            $imap = new ImapClient($mb['host'], (int)$mb['port']);
            $imap->login($mb['email'], decrypt_secret($mb['secret_enc']));
            if (!(stripos($mb['host'], 'gmail') !== false && $imap->select('[Gmail]/All Mail'))) {
                if (!$imap->select('INBOX')) throw new RuntimeException('Could not open the inbox');
            }
            $since = (int)$mb['last_run'] > 0 ? (int)$mb['last_run'] - 3 * 86400 : time() - 75 * 86400;
            $sinceStr = date('d-M-Y', $since);
            $uids = array_unique(array_merge($imap->search("SINCE $sinceStr FROM \"airbnb.com\""), $imap->search("SINCE $sinceStr FROM \"booking.com\"")));
            sort($uids);
            $uids = array_slice($uids, -MAX_MESSAGES_PER_RUN);
            $messages = [];
            foreach ($uids as $uid) $messages[] = $imap->fetch($uid);
            $imap->logout();
        }
        $parsed = array_map('parse_message', array_filter($messages));
        usort($parsed, fn($a, $b) => $a['date'] <=> $b['date']);
        foreach ($parsed as $m) {
            $seen = q('SELECT outcome FROM ags_mail_seen WHERE mailbox_id = ? AND msg_key = ?', [$mb['id'], $m['key']])->fetch();
            if ($seen && in_array($seen['outcome'], ['done', 'skipped'], true)) continue;
            $stats['read']++;
            [$outcome, $reason] = apply_email(read_booking_email($m), 'mail sync: ' . $mb['label']);
            $stats[$outcome]++;
            q('DELETE FROM ags_mail_seen WHERE mailbox_id = ? AND msg_key = ?', [$mb['id'], $m['key']]);
            q('INSERT INTO ags_mail_seen (mailbox_id, msg_key, at, outcome) VALUES (?, ?, ?, ?)', [$mb['id'], $m['key'], time(), $outcome]);
            q('DELETE FROM ags_mail_review WHERE mailbox_id = ? AND msg_key = ?', [$mb['id'], $m['key']]);
            if ($outcome === 'unmatched') q('INSERT INTO ags_mail_review (mailbox_id, msg_key, at, subject, reason) VALUES (?, ?, ?, ?, ?)',
                [$mb['id'], $m['key'], $m['date'], mb_substr($m['subject'], 0, 250), mb_substr($reason, 0, 250)]);
        }
        $moved = advance_statuses();
        $summary = sprintf('%d new emails read · %d bookings updated · %d need review%s', $stats['read'], $stats['done'], $stats['unmatched'], $moved ? " · $moved statuses moved on" : '');
    } catch (Throwable $e) {
        $status = 'error'; $summary = $e->getMessage();
    }
    $now = time();
    q('UPDATE ags_mailboxes SET last_run = ?, next_run = ?, last_status = ?, last_summary = ? WHERE id = ?',
      [$now, next_run($mb['schedule'], $now), $status, mb_substr($summary, 0, 250), $mb['id']]);
    audit('mail sync', 'mail_sync', '', $mb['label'], $summary);
    return $summary;
}

// ---- calendar (iCal) links -------------------------------------------------------
function ics_events(string $ics, array $feed): array {
    $lines = preg_split('/\r?\n/', preg_replace('/\r?\n[ \t]/', '', $ics));
    $events = []; $cur = null;
    foreach ($lines as $l) {
        if ($l === 'BEGIN:VEVENT') $cur = [];
        elseif ($l === 'END:VEVENT') { if ($cur !== null) $events[] = $cur; $cur = null; }
        elseif ($cur !== null && str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $cur[strtoupper(explode(';', $k)[0])] = str_replace(['\\n', '\\,', '\\;'], ["\n", ',', ';'], $v); }
    }
    $out = [];
    foreach ($events as $e) {
        $ci = preg_match('/^(\d{4})(\d{2})(\d{2})/', $e['DTSTART'] ?? '', $a) ? "$a[1]-$a[2]-$a[3]" : null;
        $co = preg_match('/^(\d{4})(\d{2})(\d{2})/', $e['DTEND'] ?? '', $b) ? "$b[1]-$b[2]-$b[3]" : null;
        if (!$ci || !$co || $co <= $ci) continue;
        $sum = trim($e['SUMMARY'] ?? '');
        if (($feed['channel'] ?? '') === 'Airbnb' && stripos($sum, 'reserved') === false) continue; // host blocks
        $ev = ['id' => 'ical-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $feed['id']) . '-' . substr(sha1($e['UID'] ?? "$ci$co$sum"), 0, 12), 'checkIn' => $ci, 'checkOut' => $co, 'summary' => mb_substr($sum, 0, 80)];
        if (preg_match('#https://\S+/reservations/details/([A-Z0-9]+)#', $e['DESCRIPTION'] ?? '', $x)) { $ev['link'] = $x[0]; $ev['ref'] = $x[1]; }
        if (preg_match('/Last 4 Digits\)?:\s*(\d{4})/', $e['DESCRIPTION'] ?? '', $x)) $ev['phoneLast4'] = $x[1];
        $out[] = $ev;
    }
    usort($out, fn($a, $b) => strcmp($a['checkIn'], $b['checkIn']));
    return $out;
}
function run_calendars(): string {
    $n = 0; $errs = [];
    foreach (CITIES as $city) {
        $cfg = get_doc($city, 'config', 'sync');
        $results = [];
        foreach (($cfg['data']['feeds'] ?? []) as $f) {
            if (empty($f['id']) || !str_starts_with((string)($f['url'] ?? ''), 'https://')) continue;
            $ch = curl_init($f['url']);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 25, CURLOPT_USERAGENT => 'AuraGrandStayLedger/1.0', CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
            $ics = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
            if ($ics === false || $code >= 400) { $results[$f['id']] = ['ok' => false, 'error' => "Download failed (HTTP $code)"]; $errs[] = $f['channel'] ?? 'calendar'; continue; }
            $events = ics_events((string)$ics, $f);
            write_doc('set', $city, 'icalfeeds', $f['id'], ['channel' => $f['channel'] ?? '', 'unitId' => $f['unitId'] ?? '', 'fetchedAt' => gmdate('c'), 'events' => $events], 'calendar sync');
            $results[$f['id']] = ['ok' => true, 'events' => count($events)]; $n++;
        }
        if ($results) write_doc('set', $city, 'config', 'syncstatus', ['lastRun' => gmdate('c'), 'schedule' => 'Every 3 hours', 'feeds' => $results,
            'emailChecked' => true, 'summary' => count($results) . ' calendar links checked'], 'calendar sync');
    }
    set_setting('calendars_last_run', time());
    return "$n calendars refreshed" . ($errs ? ' · failed: ' . implode(', ', $errs) : '');
}
