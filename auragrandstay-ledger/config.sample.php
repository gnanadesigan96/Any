<?php
// Copy to config.php (or, safer, to ledger-config.php one folder ABOVE the web root) and fill in.
// It holds passwords and the encryption key: never share it or commit it to git.
if (!defined('LEDGER')) { http_response_code(404); exit; }
return [
    'db' => [
        'driver' => 'mysql',
        // Hostinger: hPanel → Databases → MySQL Databases. Create a database and user, copy them here.
        'host' => 'localhost',
        'name' => 'u000000000_ledger',
        'user' => 'u000000000_ledger',
        'pass' => 'CHANGE-ME',
    ],
    // Encrypts mailbox and WhatsApp passwords stored in the database. setup.php gives you one to paste.
    'secret_key' => 'CHANGE-ME',
    // Asked once by setup.php. Any long random text (16+ characters).
    'setup_key' => 'CHANGE-ME-to-a-long-random-setup-key',
];
