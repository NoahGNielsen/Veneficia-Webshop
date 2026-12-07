<?php
// Copy this to config.php in the folder ABOVE the web root on the server, and fill in the real values.
// It is read by src/assets/php/db.php.
$GLOBALS['db_config'] = [
    'servername' => 'localhost',
    'username' => '...',
    'password' => '...',
    'dbname' => '...'
];
// Who the shop's e-mails (order confirmations) come from. Read by src/assets/php/mail.php. fromAddress must be on a
// domain with an SPF record that allows the web host (see mail.php), or the mails are refused or flagged as phishing.
// replyTo is optional: where customers' replies go.
$GLOBALS['mail_config'] = [
    'fromAddress' => 'noreply@veneficia.noahgajnielsen.dk',
    'fromName' => 'Veneficia',
    // 'replyTo' => 'kontakt@...',
];
