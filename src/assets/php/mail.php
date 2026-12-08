<?php
// Sends the shop's e-mails through Simply's mail server for scripts (websmtp.simply.com) over authenticated SMTP, with
// PHP's own sockets, so no library has to be deployed. The account is $GLOBALS['mail_config'] in config.php, one level
// above the web root (see config.example.php): fromAddress is a mailbox at Simply and addressPassword its password.
//
// Why not PHP's mail(): on Simply's web hosting it goes out through localsmtp.web.simply.com (94.231.103.98), which
// isn't in spf.simply.com and doesn't DKIM-sign. noahgajnielsen.dk's DMARC policy is p=reject and covers its
// subdomains, so Gmail and Outlook refused every mail. Mail sent through websmtp.simply.com leaves from a server
// spf.simply.com lists, so it passes SPF (and DMARC) as long as fromAddress's domain has an SPF record with
// include:spf.simply.com, which noahgajnielsen.dk has. The mailbox only sends: the domain's MX records stay at Proton.

// The live shop, for links in e-mails (they can't be relative, and HTTP_HOST comes from the visitor)
const SHOP_URL = 'https://veneficia.noahgajnielsen.dk';
const MAIL_DEFAULT_FROM_NAME = 'Veneficia';
// Not smtp.simply.com: that one is for mail programs and refuses web servers ("Relay from servers and automated mails
// are not allowed, use websmtp.simply.com instead")
const MAIL_SMTP_HOST = 'websmtp.simply.com';
const MAIL_SMTP_PORT = 587;    // STARTTLS, which is required before logging in (port 465 would be TLS from the first byte)
const MAIL_SMTP_TIMEOUT = 15;  // seconds, for the connection and for each reply
const MAIL_LOG_MAX_BYTES = 1048576; // mail.log is moved to mail.log.old past this, so it can't fill the disk

// Writes one line about the shop's e-mails to mail.log, next to config.php above the web root (FTP reaches it, the web
// doesn't), and to PHP's own log. Simply's control panel lists PHP's errors and may leave out what error_log() writes,
// so mail.log is where to see what happened to an e-mail. Never the recipient (personal data) or the password.
function mailLog(string $line): void
{
    error_log("sendMail: $line");
    $file = dirname($_SERVER['DOCUMENT_ROOT']) . '/mail.log';
    if (is_file($file) && filesize($file) > MAIL_LOG_MAX_BYTES) {
        @rename($file, "$file.old");
    }
    @file_put_contents($file, date('Y-m-d H:i:s') . " $line
", FILE_APPEND | LOCK_EX);
}

// Sends one e-mail as multipart/alternative: $html for mail programs that show HTML, $text for the rest (and for spam
// filters, which trust a mail with a plain-text part more). Returns whether the mail server accepted it.
function sendMail(string $to, string $subject, string $html, string $text): bool
{
    $configFile = dirname($_SERVER['DOCUMENT_ROOT']) . '/config.php';
    if (is_file($configFile)) {
        require_once $configFile;
    }
    $config = is_array($GLOBALS['mail_config'] ?? null) ? $GLOBALS['mail_config'] : [];
    $from = is_string($config['fromAddress'] ?? null) ? trim($config['fromAddress']) : '';
    $password = is_string($config['addressPassword'] ?? null) ? $config['addressPassword'] : '';
    $fromName = is_string($config['fromName'] ?? null) ? $config['fromName'] : MAIL_DEFAULT_FROM_NAME;
    $replyTo = is_string($config['replyTo'] ?? null) ? trim($config['replyTo']) : null;
    $host = is_string($config['smtpHost'] ?? null) ? $config['smtpHost'] : MAIL_SMTP_HOST;
    $port = is_int($config['smtpPort'] ?? null) ? $config['smtpPort'] : MAIL_SMTP_PORT;

    if ($password === '') {
        mailLog('no addressPassword in mail_config in config.php');
        return false;
    }
    // The addresses go into SMTP commands and headers. FILTER_VALIDATE_EMAIL refuses control characters, and nothing
    // with whitespace (line breaks included) or angle brackets gets through, so no address can add a command or header.
    $safe = fn(string $address): bool => strlen($address) <= 254 && filter_var($address, FILTER_VALIDATE_EMAIL)
        && !preg_match('/[\s<>]/', $address);
    if (!$safe($to) || !$safe($from) || ($replyTo !== null && !$safe($replyTo))) {
        mailLog('invalid recipient, sender or reply-to address');
        return false;
    }

    $boundary = 'veneficia-' . bin2hex(random_bytes(16));
    $part = fn(string $type, string $body): string => "--$boundary\r\n"
        . "Content-Type: $type; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($body));
    $body = $part('text/plain', $text) . $part('text/html', $html) . "--$boundary--\r\n";

    $oneLine = fn(string $value): string => str_replace(["\r", "\n"], '', $value);
    $headers = [
        'Date' => date(DATE_RFC2822),
        'Message-ID' => '<' . bin2hex(random_bytes(16)) . substr($from, strrpos($from, '@')) . '>',
        'From' => mb_encode_mimeheader($oneLine($fromName), 'UTF-8', 'B') . " <$from>",
        'To' => $to,
        'Subject' => mb_encode_mimeheader($oneLine($subject), 'UTF-8', 'B', "\r\n", strlen('Subject: ')),
        'MIME-Version' => '1.0',
        'Content-Type' => "multipart/alternative; boundary=\"$boundary\"",
        'X-Auto-Response-Suppress' => 'All', // no out-of-office replies to an address nobody reads
    ];
    if ($replyTo !== null) {
        $headers['Reply-To'] = $replyTo;
    }
    $message = '';
    foreach ($headers as $name => $value) {
        $message .= "$name: $value\r\n";
    }
    // Ends in CRLF (the closing boundary does), as the end-of-data line in smtpSend needs
    $message .= "\r\n" . $body;

    return smtpSend($host, $port, $from, $password, $from, $to, $message);
}

// Hands one message to the SMTP server: TLS (with the server's certificate checked) before anything else, then the
// login, the envelope and the message. Returns whether the server accepted it. Any other reply is logged, without the
// command (it can hold the password), and ends the session.
function smtpSend(string $host, int $port, string $user, string $password, string $from, string $to, string $message): bool
{
    $cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
        | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0);
    $context = stream_context_create(['ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => $host,
        'crypto_method' => $cryptoMethod,
    ]]);
    $implicitTls = $port === 465;
    $socket = @stream_socket_client(($implicitTls ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr,
        MAIL_SMTP_TIMEOUT, STREAM_CLIENT_CONNECT, $context);
    if ($socket === false) {
        mailLog("could not connect to $host:$port ($errno $errstr)");
        return false;
    }
    stream_set_timeout($socket, MAIL_SMTP_TIMEOUT);

    $write = function (string $data) use ($socket): bool {
        while ($data !== '') {
            $written = fwrite($socket, $data);
            if ($written === false || $written === 0) {
                return false;
            }
            $data = substr($data, $written);
        }
        return true;
    };
    // Sends $command (null: sends nothing, only reads) and reads the reply, which can run over several lines
    // ("250-..." up to "250 ..."). Throws unless the reply's code is one of $codes. Returns the reply's text.
    $expect = function (string $step, ?string $command, array $codes) use ($socket, $write): string {
        if ($command !== null && !$write($command . "\r\n")) {
            throw new RuntimeException("$step: the connection broke");
        }
        $reply = '';
        do {
            $line = fgets($socket, 1024);
            if ($line === false || strlen($reply) > 16384) {
                throw new RuntimeException("$step: no reply (timed out or the connection broke)");
            }
            $reply .= $line;
        } while (isset($line[3]) && $line[3] === '-');
        if (!in_array((int)substr($line, 0, 3), $codes, true)) {
            throw new RuntimeException("$step: " . substr(trim($reply), 0, 300));
        }
        return $reply;
    };

    $ehloName = parse_url(SHOP_URL, PHP_URL_HOST);
    try {
        $expect('greeting', null, [220]);
        $ehlo = $expect('EHLO', "EHLO $ehloName", [250]);
        if (!$implicitTls) {
            // Never log in over a connection that isn't encrypted
            if (!preg_match('/^250[ -]STARTTLS\b/mi', $ehlo)) {
                throw new RuntimeException('the server does not offer STARTTLS');
            }
            $expect('STARTTLS', 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, $cryptoMethod)) {
                throw new RuntimeException('the TLS handshake failed');
            }
            $ehlo = $expect('EHLO after STARTTLS', "EHLO $ehloName", [250]);
        }
        if (preg_match('/^250[ -]AUTH\b.*\bPLAIN\b/mi', $ehlo)) {
            $expect('login', 'AUTH PLAIN ' . base64_encode("\0$user\0$password"), [235]);
        } else {
            $expect('login', 'AUTH LOGIN', [334]);
            $expect('login', base64_encode($user), [334]);
            $expect('login', base64_encode($password), [235]);
        }
        $expect('MAIL FROM', "MAIL FROM:<$from>", [250]);
        $expect('RCPT TO', "RCPT TO:<$to>", [250, 251]);
        $expect('DATA', 'DATA', [354]);
        // A line that starts with a dot gets a second one, so it can't be read as the end of the message
        if (!$write(preg_replace('/^\./m', '..', $message) . ".\r\n")) {
            throw new RuntimeException('message: the connection broke');
        }
        $accepted = $expect('message', null, [250]);
        $write("QUIT\r\n");
        // A receipt in the log too, without the recipient: the server's queue id is what Simply's support needs to
        // trace a mail that was accepted but never arrived, and the line shows that sending works
        mailLog("$host accepted the mail (" . substr(trim($accepted), 0, 200) . ')');
        return true;
    } catch (RuntimeException $e) {
        mailLog("$host:$port refused the mail at " . $e->getMessage());
        return false;
    } finally {
        fclose($socket);
    }
}
