<?php
// Copy this file to config.php on the server and fill in the values.
// config.php holds passwords: never share it or commit it to git.
if (!defined('LEDGER')) { http_response_code(404); exit; }
return [
    'db' => [
        'driver' => 'mysql',
        // Hostinger: hPanel → Databases → MySQL Databases. Create a database and user, then copy them here.
        'host' => 'localhost',
        'name' => 'u000000000_ledger',
        'user' => 'u000000000_ledger',
        'pass' => 'CHANGE-ME',
    ],
    // Used once on setup.php. Any long random text, at least 16 characters.
    'setup_key' => 'CHANGE-ME-to-a-long-random-setup-key',
    // Lets the daily booking sync write to the ledger. Long random text, at least 32 characters.
    'sync_token' => 'CHANGE-ME-to-a-long-random-token-of-at-least-32-characters',
];
