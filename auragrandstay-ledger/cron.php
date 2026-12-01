<?php
// Runs due mail syncs and calendar refreshes. Hostinger: hPanel → Advanced → Cron Jobs, every 15 minutes:
//   /usr/bin/php /home/<user>/domains/ledger.auragrandstay.in/public_html/cron.php
declare(strict_types=1);
define('LEDGER', 1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/lib.php';
require __DIR__ . '/mail.php';
date_default_timezone_set(TZ);

$lock = fopen(sys_get_temp_dir() . '/ags-ledger-cron.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo "Another sync is running.\n"; exit; }
set_time_limit(600);

foreach (q('SELECT * FROM ags_mailboxes WHERE enabled = 1 AND next_run <= ?', [time()])->fetchAll() as $mb) {
    echo $mb['label'], ': ', run_mailbox($mb), "\n";
}
if (time() - (int)setting('calendars_last_run', 0) >= 3 * 3600 - 60) echo 'Calendars: ', run_calendars(), "\n";
