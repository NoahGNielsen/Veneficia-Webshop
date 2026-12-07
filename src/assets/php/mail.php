<?php
// Sends the shop's e-mails with PHP's mail() (the web host's own mail server), so no library has to be deployed.
// The sender is $GLOBALS['mail_config'] in config.php, one level above the web root (see config.example.php). It must
// be an address on a domain the web host sends mail for, or the mail fails SPF. noahgajnielsen.dk's DMARC policy is
// p=reject and covers its subdomains too, so a failing mail is refused by Gmail/Outlook and flagged by others.
// veneficia.noahgajnielsen.dk therefore needs its own SPF record (SPF isn't inherited from the parent domain):
//   veneficia.noahgajnielsen.dk  TXT  "v=spf1 include:spf.simply.com -all"

// The live shop, for links in e-mails (they can't be relative, and HTTP_HOST comes from the visitor)
const SHOP_URL = 'https://veneficia.noahgajnielsen.dk';
const MAIL_DEFAULT_FROM = 'noreply@veneficia.noahgajnielsen.dk';
const MAIL_DEFAULT_FROM_NAME = 'Veneficia';

// Sends one e-mail as multipart/alternative: $html for mail programs that show HTML, $text for the rest (and for spam
// filters, which trust a mail with a plain-text part more). Returns whether the mail server accepted it.
function sendMail(string $to, string $subject, string $html, string $text): bool
{
    $configFile = dirname($_SERVER['DOCUMENT_ROOT']) . '/config.php';
    if (is_file($configFile)) {
        require_once $configFile;
    }
    $config = is_array($GLOBALS['mail_config'] ?? null) ? $GLOBALS['mail_config'] : [];
    $from = is_string($config['fromAddress'] ?? null) ? $config['fromAddress'] : MAIL_DEFAULT_FROM;
    $fromName = is_string($config['fromName'] ?? null) ? $config['fromName'] : MAIL_DEFAULT_FROM_NAME;
    $replyTo = is_string($config['replyTo'] ?? null) ? $config['replyTo'] : null;

    // FILTER_VALIDATE_EMAIL refuses line breaks, so no address can add headers of its own. The envelope sender (-f) is
    // held to plain characters too, since it goes on the sendmail command line.
    if (strlen($to) > 254 || !filter_var($to, FILTER_VALIDATE_EMAIL)
        || !filter_var($from, FILTER_VALIDATE_EMAIL) || !preg_match('/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+$/', $from)
        || ($replyTo !== null && !filter_var($replyTo, FILTER_VALIDATE_EMAIL))) {
        error_log('sendMail: invalid recipient, sender or reply-to address');
        return false;
    }

    $boundary = 'veneficia-' . bin2hex(random_bytes(16));
    $part = fn(string $type, string $body): string => "--$boundary\r\n"
        . "Content-Type: $type; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($body));
    $body = $part('text/plain', $text) . $part('text/html', $html) . "--$boundary--\r\n";

    // An array of headers: PHP itself refuses any value with a line break in it
    $headers = [
        'From' => mb_encode_mimeheader($fromName, 'UTF-8', 'B') . " <$from>",
        'MIME-Version' => '1.0',
        'Content-Type' => "multipart/alternative; boundary=\"$boundary\"",
        'X-Auto-Response-Suppress' => 'All', // no out-of-office replies to an address nobody reads
    ];
    if ($replyTo !== null) {
        $headers['Reply-To'] = $replyTo;
    }
    return mail($to, mb_encode_mimeheader($subject, 'UTF-8', 'B'), $body, $headers, '-f' . $from);
}
