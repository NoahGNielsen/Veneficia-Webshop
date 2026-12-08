<?php
// Copy this to config.php in the folder ABOVE the web root on the server, and fill in the real values.
// It is read by src/assets/php/db.php.
$GLOBALS['db_config'] = [
    'servername' => 'localhost',
    'username' => '...',
    'password' => '...',
    'dbname' => '...'
];
// The mailbox the shop's e-mails (order confirmations) are sent from, through Simply's mail server. Read by
// src/assets/php/mail.php. fromAddress is a mail account created at Simply and addressPassword its password. Its domain
// needs an SPF record with include:spf.simply.com, or the mails are refused (see mail.php).
// replyTo is optional: where customers' replies go (the mailbox at Simply receives nothing, as the MX is at Proton).
// smtpHost and smtpPort are optional too: websmtp.simply.com and 587 (STARTTLS) unless set.
$GLOBALS['mail_config'] = [
    'fromAddress' => 'noreply-veneficia@noahgajnielsen.dk',
    'fromName' => 'Veneficia',
    'addressPassword' => '...',
    // 'replyTo' => 'kontakt@...',
];
