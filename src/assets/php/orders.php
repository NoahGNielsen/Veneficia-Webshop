<?php
// Shared helpers for orders (admin order list and order page, the order confirmation page and its e-mail)
require_once __DIR__ . '/db.php';

// Every order status, in the order an order goes through them. Stored in VeneficiaOrdre.ordreStatus.
const ORDER_STATUSES = [
    'paid' => 'Betalt',
    'packed' => 'Pakket',
    'shipped' => 'Afsendt',
    'delivered' => 'Leveret',
];

function orderStatusLabel(string $status): string
{
    return ORDER_STATUSES[$status] ?? $status;
}

// The status an order moves on to from $status ('paid' -> 'packed' ...), or null for the last one or an unknown status
function nextOrderStatus(string $status): ?string
{
    $statuses = array_keys(ORDER_STATUSES);
    $index = array_search($status, $statuses, true);
    return $index === false ? null : ($statuses[$index + 1] ?? null);
}

// Moves an order one step on, but only if it still has the status $from: a double click, or two employees clicking at
// once, can't make it skip a step. True if the order moved.
function advanceOrderStatus(int $orderId, string $from): bool
{
    $to = nextOrderStatus($from);
    if ($to === null) {
        return false;
    }
    $stmt = getDb()->prepare('UPDATE VeneficiaOrdre SET ordreStatus = ? WHERE ordreID = ? AND ordreStatus = ?');
    $stmt->execute([$to, $orderId, $from]);
    return $stmt->rowCount() === 1;
}

// The small form with the button that moves an order one step on ("Marker pakket"), posted to $action. Empty when the
// order is at its last step. $class goes on the button.
function advanceOrderForm(int $orderId, string $status, string $action, string $class = 'button--tonal'): string
{
    $to = nextOrderStatus($status);
    if ($to === null) {
        return '';
    }
    $label = mb_strtolower(ORDER_STATUSES[$to]);
    return '<form class="advance-form" method="post" action="' . htmlspecialchars($action) . '">'
        . '<input type="hidden" name="csrfToken" value="' . htmlspecialchars(csrfToken()) . '">'
        . '<input type="hidden" name="advanceFrom" value="' . htmlspecialchars($status) . '">'
        . '<button type="submit" class="advance-button ' . htmlspecialchars($class) . '" name="advance" value="' . $orderId . '"'
        . ' aria-label="Marker ordre #' . $orderId . ' som ' . htmlspecialchars($label) . '">'
        . 'Marker ' . htmlspecialchars($label) . '</button></form>';
}

// One order as the customer sees it (/ordreConfimation and the confirmation e-mail): delivery, name, e-mail, discount
// code, shipping, plus 'lines' (name, variant, quantity, price) and 'total'. $customerId is the order's owner, or null
// for a guest order. The owner is in the WHERE, so a wrong owner gets null, as does an order that doesn't exist.
function orderDetails(int $orderId, ?int $customerId): ?array
{
    $db = getDb();
    $stmt = $db->prepare(
        'SELECT o.ordreID, o.ordredAt, o.addressLine, o.addressPostalCode, o.addressCity, o.shippingPrice, o.discountAmount, d.code,
                COALESCE(c.firstName, o.guestFirstName) AS firstName, COALESCE(c.lastName, o.guestLastName) AS lastName,
                COALESCE(c.email, o.guestEmail) AS email
         FROM VeneficiaOrdre o
         LEFT JOIN VeneficiaCustomers c ON c.VeneficiaCustomerId = o.customerId
         LEFT JOIN VeneficiaDiscountCodes d ON d.discountCodeID = o.discountCodeId
         WHERE o.ordreID = ? AND ' . ($customerId !== null ? 'o.customerId = ?' : 'o.customerId IS NULL')
    );
    $stmt->execute($customerId !== null ? [$orderId, $customerId] : [$orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        return null;
    }

    $stmt = $db->prepare(
        'SELECT o.quantity, o.itemPrice, v.varriantName, i.itemName
         FROM VeneficiaOrdreItems o
         JOIN VeneficiaItemVariants v ON v.itemVariantId = o.itemVariantId
         JOIN VeneficiaItems i ON i.itemId = v.itemId
         WHERE o.ordreId = ?'
    );
    $stmt->execute([$order['ordreID']]);
    $order['lines'] = $stmt->fetchAll();
    $order['total'] = (float)$order['shippingPrice'] - (float)$order['discountAmount'];
    foreach ($order['lines'] as $line) {
        $order['total'] += (float)$line['itemPrice'] * $line['quantity'];
    }
    return $order;
}
