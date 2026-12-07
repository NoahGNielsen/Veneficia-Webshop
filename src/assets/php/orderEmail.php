<?php
// The order confirmation e-mail, sent by checkout.php right after an order is placed. It says what
// /ordreConfimation says: thanks, order number, date, delivery address, the lines, discount, shipping and total.
//
// E-mail programs can't read mainStyle.css or CSS variables (and drop <style> or web fonts more often than not), so
// the mail is built from tables with inline styles, system font fallbacks for Raleway/Lora/Cinzel, and these copies of
// the palette in mainStyle.css's :root. Change them together. MASTER.md, "E-mails", has the layout.
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/products.php';

const EMAIL_PALETTE = [
    'parchment' => '#F5F0E6', // --palette-parchment, the page behind the card
    'canvas' => '#FFFCF5',    // --palette-canvas, the card
    'sand' => '#DED5C3',      // --palette-sand, dividers
    'moss' => '#3B4D2E',      // --palette-moss, the band with the wordmark
    'amethyst' => '#733B9B',  // --palette-amethyst, the button and links
    'night' => '#1F2619',     // --palette-night, text
    'olive' => '#5B6250',     // --palette-olive, muted text
    'white' => '#FFFFFF',     // --palette-white, the button's text
];
const EMAIL_FONT_BODY = "Raleway, 'Segoe UI', Helvetica, Arial, sans-serif";
const EMAIL_FONT_HEADING = "Lora, Georgia, 'Times New Roman', serif";
const EMAIL_FONT_BRAND = "Cinzel, Georgia, 'Times New Roman', serif";

// Sends order $orderId's confirmation to the customer's e-mail (or the guest's). $customerId is the order's owner, or
// null for a guest order. Returns whether the mail server accepted it.
function sendOrderConfirmation(int $orderId, ?int $customerId): bool
{
    $order = orderDetails($orderId, $customerId);
    if ($order === null || !is_string($order['email'])) {
        return false;
    }
    $subject = 'Ordrebekræftelse (ordre ' . (int)$order['ordreID'] . ') - Veneficia';
    return sendMail($order['email'], $subject, orderEmailHtml($order, $customerId !== null), orderEmailText($order, $customerId !== null));
}

// "Røgelse (Lavendel)", or just the name when the variant has none
function orderEmailLineName(array $line): string
{
    return $line['itemName'] . ($line['varriantName'] !== '' ? ' (' . $line['varriantName'] . ')' : '');
}

// The plain-text part
function orderEmailText(array $order, bool $hasAccount): string
{
    $lines = [
        'Tak for din ordre, ' . $order['firstName'] . '!',
        'Vi har modtaget din bestilling.',
        '',
        'Ordrenummer: ' . (int)$order['ordreID'],
        'Bestilt: ' . date('d-m-Y H:i', strtotime($order['ordredAt'])),
        '',
        'LEVERES TIL',
        $order['firstName'] . ' ' . $order['lastName'],
        $order['addressLine'],
        $order['addressPostalCode'] . ' ' . $order['addressCity'],
        '',
        'VARER',
    ];
    foreach ($order['lines'] as $line) {
        $lines[] = (int)$line['quantity'] . ' x ' . orderEmailLineName($line) . ' à ' . formatPrice($line['itemPrice'])
            . ' = ' . formatPrice((float)$line['itemPrice'] * $line['quantity']);
    }
    $lines[] = '';
    if ($order['code'] !== null || (float)$order['discountAmount'] > 0) {
        $lines[] = 'Rabat' . ($order['code'] !== null ? ' (' . $order['code'] . ')' : '') . ': -' . formatPrice($order['discountAmount']);
    }
    $lines[] = 'Fragt: ' . formatPrice($order['shippingPrice']);
    $lines[] = 'Total: ' . formatPrice($order['total']);
    $lines[] = '';
    if ($hasAccount) {
        $lines[] = 'Se ordren: ' . SHOP_URL . '/ordreConfimation?id=' . (int)$order['ordreID'];
    }
    $lines[] = 'Shop videre: ' . SHOP_URL . '/products';
    $lines[] = '';
    $lines[] = 'Venlig hilsen';
    $lines[] = 'Veneficia';
    return implode("\r\n", $lines) . "\r\n";
}

// The HTML part. Every value from the order is escaped, since names, addresses and product names are typed by people.
function orderEmailHtml(array $order, bool $hasAccount): string
{
    $c = EMAIL_PALETTE;
    $e = fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body = 'font-family:' . EMAIL_FONT_BODY . ';font-size:16px;line-height:24px;color:' . $c['night'];
    $heading = 'font-family:' . EMAIL_FONT_HEADING . ';font-weight:600;color:' . $c['night'] . ';margin:0';
    $muted = 'color:' . $c['olive'];
    $cell = 'padding:12px 0;border-bottom:1px solid ' . $c['sand'] . ';vertical-align:top';
    $num = 'text-align:right;white-space:nowrap';
    $orderId = (int)$order['ordreID'];

    $rows = '';
    foreach ($order['lines'] as $line) {
        $rows .= '<tr>'
            . '<td style="' . $cell . '"><strong style="font-weight:600">' . $e($line['itemName']) . '</strong>'
            . ($line['varriantName'] !== '' ? '<br><span style="' . $muted . ';font-size:14px">' . $e($line['varriantName']) . '</span>' : '')
            . '<br><span style="' . $muted . ';font-size:14px">' . (int)$line['quantity'] . ' × ' . $e(formatPrice($line['itemPrice'])) . '</span></td>'
            . '<td style="' . $cell . ';' . $num . '">' . $e(formatPrice((float)$line['itemPrice'] * $line['quantity'])) . '</td>'
            . '</tr>';
    }
    $sumRow = fn(string $label, string $value): string => '<tr><td style="padding:8px 0 0;vertical-align:top">' . $label . '</td>'
        . '<td style="padding:8px 0 0;vertical-align:top;' . $num . '">' . $value . '</td></tr>';
    if ($order['code'] !== null || (float)$order['discountAmount'] > 0) {
        $rows .= $sumRow('Rabat' . ($order['code'] !== null ? ' (' . $e($order['code']) . ')' : ''), '-' . $e(formatPrice($order['discountAmount'])));
    }
    $rows .= $sumRow('Fragt', $e(formatPrice($order['shippingPrice'])));
    $rows .= '<tr><td style="padding:16px 0 0;font-family:' . EMAIL_FONT_HEADING . ';font-weight:600;font-size:20px;line-height:28px">Total</td>'
        . '<td style="padding:16px 0 0;font-family:' . EMAIL_FONT_HEADING . ';font-weight:600;font-size:20px;line-height:28px;' . $num . '">'
        . $e(formatPrice($order['total'])) . '</td></tr>';

    $button = '<a href="' . $e(SHOP_URL . '/products') . '" style="display:inline-block;background:' . $c['amethyst'] . ';color:' . $c['white']
        . ';font-family:' . EMAIL_FONT_BODY . ';font-size:16px;font-weight:600;line-height:48px;padding:0 32px;border-radius:999px;text-decoration:none">Shop videre</a>';
    $orderLink = $hasAccount
        ? '<p style="margin:16px 0 0"><a href="' . $e(SHOP_URL . '/ordreConfimation?id=' . $orderId) . '" style="color:' . $c['amethyst'] . '">Se ordren på siden</a></p>'
        : '';

    return '<!DOCTYPE html>
<html lang="da">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>Ordrebekræftelse - Veneficia</title>
</head>
<body style="margin:0;padding:0;background:' . $c['parchment'] . '">
<div style="display:none;max-height:0;overflow:hidden">Ordrenummer ' . $orderId . ' · Total ' . $e(formatPrice($order['total'])) . '</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $c['parchment'] . '">
<tr><td align="center" style="padding:24px 16px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:' . $c['canvas'] . ';border:1px solid ' . $c['sand'] . ';border-radius:16px;overflow:hidden;' . $body . '">
<tr><td style="background:' . $c['moss'] . ';padding:20px 32px;font-family:' . EMAIL_FONT_BRAND . ';font-size:24px;font-weight:600;letter-spacing:1px;color:' . $c['parchment'] . '">Veneficia</td></tr>
<tr><td style="padding:32px">
<h1 style="' . $heading . ';font-size:28px;line-height:36px">Tak for din ordre, ' . $e($order['firstName']) . '!</h1>
<p style="margin:8px 0 0">Vi har modtaget din bestilling.</p>
<p style="margin:24px 0 0"><span style="' . $muted . ';font-size:14px">Ordrenummer</span><br>'
        . '<strong style="font-family:' . EMAIL_FONT_HEADING . ';font-size:24px;line-height:32px">' . $orderId . '</strong></p>
<p style="margin:4px 0 0;' . $muted . ';font-size:14px">Bestilt ' . $e(date('d-m-Y H:i', strtotime($order['ordredAt']))) . '</p>

<h2 style="' . $heading . ';font-size:20px;line-height:28px;margin-top:32px">Leveres til</h2>
<p style="margin:8px 0 0">' . $e($order['firstName'] . ' ' . $order['lastName']) . '<br>' . $e($order['addressLine']) . '<br>'
        . $e($order['addressPostalCode'] . ' ' . $order['addressCity']) . '</p>

<h2 style="' . $heading . ';font-size:20px;line-height:28px;margin-top:32px">Varer</h2>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin-top:8px;' . $body . '">' . $rows . '</table>

<p style="margin:32px 0 0">' . $button . '</p>' . $orderLink . '
</td></tr>
<tr><td style="padding:20px 32px;border-top:1px solid ' . $c['sand'] . ';font-size:14px;line-height:20px;' . $muted . '">'
        . 'Du får denne mail, fordi du har bestilt hos <a href="' . $e(SHOP_URL) . '" style="color:' . $c['amethyst'] . '">Veneficia</a>.</td></tr>
</table>
</td></tr>
</table>
</body>
</html>';
}
