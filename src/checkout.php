<?php
// Checkout: the customer checks their basket and enters a delivery address. Payment isn't built yet, so placing the
// order skips straight to /ordreConfimation and the order is stored as paid. The customer is then e-mailed an order
// confirmation (assets/php/orderEmail.php).
// Logged-in customers order on their account. Guests ("Fortsæt som gæst" in the basket) type their email and name,
// which are kept on the order (customerId NULL), and their session remembers the order so they can see the confirmation.
require_once $_SERVER['DOCUMENT_ROOT'] . '/assets/php/basket.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/assets/php/products.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/assets/php/discounts.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/assets/php/orderEmail.php';
startSession(false);
$customer = currentCustomer();
$customerId = $customer === null ? null : (int)$customer['VeneficiaCustomerId'];

const GUEST_ORDERS_KEPT = 20; // order ids a guest's session remembers for /ordreConfimation

// SHIPPING_RATES and SHIPPING_MAX_GRAMS (GLS Pakkeshop prices) live in assets/php/products.php, so the homepage shows
// the same prices as the checkout charges.

// Total weight of the basket in grams (variants without a weight count as 0)
function basketWeight(array $items): int
{
    $grams = 0;
    foreach ($items as $item) {
        $grams += (int)($item['varriantWeight'] ?? 0) * (int)$item['amount'];
    }
    return $grams;
}

// Fingerprint of what the customer saw (variants, amounts, prices, weights and discount code). The order is only placed
// if it still matches, so a price/weight change or a basket/code changed in another tab never orders something they
// didn't see.
function basketFingerprint(array $items, ?array $code): string
{
    $lines = [];
    foreach ($items as $item) {
        $lines[(int)$item['itemVariantId']] = (int)$item['amount'] . ':' . number_format((float)$item['varriantPrice'], 2, '.', '')
            . ':' . (int)($item['varriantWeight'] ?? 0);
    }
    ksort($lines);
    return hash('sha256', json_encode([$lines, $code === null ? null : (int)$code['discountCodeID']]));
}

// The basket lines locked for ordering. A customer's basket rows and their variants are locked, so a double click on
// "Bestil" (or two tabs) can't order the same basket twice. A guest's basket is in the session, so only the variants
// are locked (placeOrder() stops guest doubles with the checkout token). Either way two customers can't both buy the
// last one.
function lockedBasketItems(PDO $db, ?int $customerId): array
{
    if ($customerId !== null) {
        $stmt = $db->prepare(
            'SELECT b.itemVariantId, b.amount, v.itemId, v.varriantPrice, v.varriantWeight, v.inventoryCount, v.varriantName, i.itemName
             FROM VeneficiaBasketItems b
             JOIN VeneficiaItemVariants v ON v.itemVariantId = b.itemVariantId
             JOIN VeneficiaItems i ON i.itemId = v.itemId
             WHERE b.customerId = ? AND i.deletedAt IS NULL
             FOR UPDATE'
        );
        $stmt->execute([$customerId]);
        return $stmt->fetchAll();
    }
    $lines = basketLines();
    if (!$lines) {
        return [];
    }
    // Sorted ids, so two orders always lock the variants in the same order
    $ids = array_map('intval', array_keys($lines));
    sort($ids);
    $stmt = $db->prepare(
        'SELECT v.itemVariantId, v.itemId, v.varriantPrice, v.varriantWeight, v.inventoryCount, v.varriantName, i.itemName
         FROM VeneficiaItemVariants v JOIN VeneficiaItems i ON i.itemId = v.itemId
         WHERE v.itemVariantId IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND i.deletedAt IS NULL
         ORDER BY v.itemVariantId
         FOR UPDATE'
    );
    $stmt->execute($ids);
    $items = [];
    foreach ($stmt->fetchAll() as $variant) {
        $items[] = $variant + ['amount' => (int)$lines[(int)$variant['itemVariantId']]];
    }
    return $items;
}

// What a placed guest order leaves in the session: an empty basket, and the order remembered for /ordreConfimation
function rememberGuestOrder(int $orderId): void
{
    $ids = is_array($_SESSION['guestOrderIds'] ?? null) ? $_SESSION['guestOrderIds'] : [];
    $ids[] = $orderId;
    $_SESSION['guestOrderIds'] = array_slice(array_values(array_unique($ids)), -GUEST_ORDERS_KEPT);
    unset($_SESSION['basket'], $_SESSION['checkoutToken'], $_SESSION['discountCodeId']);
}

// Turns the basket into an order in one transaction: order, order lines, stock, warehouse log, empty basket.
// $customerId is null for a guest, who then gives $guest (email, firstName, lastName) and the form's $checkoutToken.
// Returns the new order's id, or null with the reasons added to $errors. $created says whether this call placed the
// order (false when a guest's double click found the order the first click placed), so it's only e-mailed once.
function placeOrder(?int $customerId, ?array $guest, string $checkoutToken, array $address, bool $saveAddress, string $fingerprint, array &$errors, ?bool &$created = null): ?int
{
    $created = false;
    $db = getDb();
    $db->beginTransaction();
    try {
        $items = lockedBasketItems($db, $customerId);

        // A guest's double click: the second request waited on the variant locks above until the first committed, and
        // now finds its order. It gets that order too (and leaves the session as the first did), instead of an error.
        if ($customerId === null) {
            $stmt = $db->prepare('SELECT ordreID FROM VeneficiaOrdre WHERE checkoutToken = ? FOR UPDATE');
            $stmt->execute([$checkoutToken]);
            $placed = $stmt->fetchColumn();
            if ($placed !== false) {
                $db->rollBack();
                rememberGuestOrder((int)$placed);
                return (int)$placed;
            }
        }
        $code = sessionDiscountCode(true);

        if (!$items) {
            $errors[] = 'Din kurv er tom.';
        } elseif (!hash_equals(basketFingerprint($items, $code), $fingerprint)) {
            $errors[] = 'Kurven eller priserne har ændret sig. Tjek ordren og bestil igen.';
        } elseif (basketWeight($items) > SHIPPING_MAX_GRAMS) {
            $errors[] = 'Ordren vejer over 20 kg og kan ikke sendes. Del den op i flere ordrer.';
        } else {
            foreach ($items as $item) {
                if ((int)$item['amount'] > (int)$item['inventoryCount']) {
                    $name = $item['itemName'] . ($item['varriantName'] !== '' ? ' (' . $item['varriantName'] . ')' : '');
                    $errors[] = 'Der er kun ' . max(0, (int)$item['inventoryCount']) . ' af ' . $name . ' på lager. Ret antallet i kurven.';
                }
            }
        }
        if ($errors) {
            $db->rollBack();
            return null;
        }

        $db->prepare(
            "INSERT INTO VeneficiaOrdre (customerId, guestEmail, guestFirstName, guestLastName, checkoutToken, ordreStatus,
                                         addressLine, addressPostalCode, addressCity, discountCodeId, discountAmount, shippingPrice)
             VALUES (?, ?, ?, ?, ?, 'paid', ?, ?, ?, ?, ?, ?)"
        )->execute([
            $customerId, $guest['email'] ?? null, $guest['firstName'] ?? null, $guest['lastName'] ?? null,
            $customerId === null ? $checkoutToken : null,
            $address['addressLine'], $address['addressPostalCode'], $address['addressCity'],
            $code === null ? null : (int)$code['discountCodeID'],
            number_format(discountFor($code, $items), 2, '.', ''),
            number_format(shippingFor($code, basketWeight($items)), 2, '.', ''),
        ]);
        $orderId = (int)$db->lastInsertId();

        // Order lines and log rows go in as one insert each
        $lineValues = [];
        $logValues = [];
        $takeStock = $db->prepare('UPDATE VeneficiaItemVariants SET inventoryCount = inventoryCount - ? WHERE itemVariantId = ?');
        foreach ($items as $item) {
            $amount = (int)$item['amount'];
            array_push($lineValues, $orderId, (int)$item['itemVariantId'], $amount, $item['varriantPrice']);
            array_push($logValues, (int)$item['itemVariantId'], $orderId, -$amount);
            $takeStock->execute([$amount, (int)$item['itemVariantId']]);
        }
        $count = count($items);
        $db->prepare('INSERT INTO VeneficiaOrdreItems (ordreId, itemVariantId, quantity, itemPrice) VALUES '
            . implode(',', array_fill(0, $count, '(?, ?, ?, ?)')))->execute($lineValues);
        $db->prepare("INSERT INTO VeneficiaWarehouseLog (itemVariantId, ordreId, changeType, quantityChange) VALUES "
            . implode(',', array_fill(0, $count, "(?, ?, 'sale', ?)")))->execute($logValues);

        if ($customerId !== null) {
            $db->prepare('DELETE FROM VeneficiaBasketItems WHERE customerId = ?')->execute([$customerId]);
            if ($saveAddress) {
                $db->prepare('UPDATE VeneficiaCustomers SET addressLine = ?, addressPostalCode = ?, addressCity = ? WHERE VeneficiaCustomerId = ?')
                    ->execute([$address['addressLine'], $address['addressPostalCode'], $address['addressCity'], $customerId]);
            }
        }
        $db->commit();
        $created = true;
        if ($customerId === null) {
            rememberGuestOrder($orderId);
        } else {
            unset($_SESSION['discountCodeId']);
        }
        return $orderId;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

// Shipping price for a basket weighing $grams (0 with a free-shipping discount code). Callers block orders over the
// max weight; the top rate is only a fallback.
function shippingFor(?array $code, int $grams): float
{
    if ($code !== null && $code['discountType'] === 'freeShipping') {
        return 0.0;
    }
    foreach (SHIPPING_RATES as $maxGrams => $price) {
        if ($grams <= $maxGrams) {
            return $price;
        }
    }
    return max(SHIPPING_RATES);
}

// The discount code form: choose or remove a code, then back to the checkout
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['applyCode', 'removeCode'], true)) {
    if (!checkCsrf($_POST['csrfToken'] ?? null)) {
        $_SESSION['checkoutMessage'] = 'Siden var udløbet. Prøv igen.';
    } elseif ($_POST['action'] === 'removeCode') {
        unset($_SESSION['discountCodeId']);
    } else {
        $typed = $_POST['discountCode'] ?? '';
        $error = applyDiscountCode(is_string($typed) ? $typed : '', basketItems(), $customerId);
        $_SESSION['checkoutMessage'] = $error ?? 'Rabatkoden er tilføjet.';
    }
    header('Location: /checkout', true, 303);
    exit;
}

// A customer's saved address fills in the form
$address = ['addressLine' => '', 'addressPostalCode' => '', 'addressCity' => ''];
if ($customerId !== null) {
    $stmt = getDb()->prepare('SELECT addressLine, addressPostalCode, addressCity FROM VeneficiaCustomers WHERE VeneficiaCustomerId = ?');
    $stmt->execute([$customerId]);
    $address = array_map('strval', $stmt->fetch() ?: []) + $address;
}
$guest = ['email' => '', 'firstName' => '', 'lastName' => ''];
$saveAddress = true;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach (array_keys($address) as $field) {
        $value = $_POST[$field] ?? '';
        $address[$field] = is_string($value) ? trim($value) : '';
    }
    $saveAddress = !empty($_POST['saveAddress']);
    $fingerprint = $_POST['basketFingerprint'] ?? '';
    $checkoutToken = $_POST['checkoutToken'] ?? '';

    if (!checkCsrf($_POST['csrfToken'] ?? null)) {
        $errors[] = 'Siden var udløbet. Prøv igen.';
    }
    if ($customerId === null) {
        foreach (array_keys($guest) as $field) {
            $value = $_POST[$field] ?? '';
            $guest[$field] = is_string($value) ? trim($value) : '';
        }
        if (strlen($guest['email']) > 254 || !filter_var($guest['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Skriv en gyldig e-mailadresse.';
        }
        if ($guest['firstName'] === '' || mb_strlen($guest['firstName']) > 100) {
            $errors[] = 'Skriv dit fornavn (højst 100 tegn).';
        }
        if ($guest['lastName'] === '' || mb_strlen($guest['lastName']) > 100) {
            $errors[] = 'Skriv dit efternavn (højst 100 tegn).';
        }
        // The token this session's checkout form was given (also stops a guest order without a session)
        if (!is_string($checkoutToken) || !is_string($_SESSION['checkoutToken'] ?? null) || !hash_equals($_SESSION['checkoutToken'], $checkoutToken)) {
            $errors[] = 'Siden var udløbet. Prøv igen.';
        }
    }
    if ($address['addressLine'] === '' || mb_strlen($address['addressLine']) > 255) {
        $errors[] = 'Skriv din adresse (højst 255 tegn).';
    }
    if ($address['addressPostalCode'] === '' || mb_strlen($address['addressPostalCode']) > 20) {
        $errors[] = 'Skriv dit postnummer (højst 20 tegn).';
    }
    if ($address['addressCity'] === '' || mb_strlen($address['addressCity']) > 100) {
        $errors[] = 'Skriv din by (højst 100 tegn).';
    }
    if (empty($_POST['acceptTerms'])) {
        $errors[] = 'Du skal acceptere handelsbetingelserne.';
    }

    if (!$errors) {
        $orderId = placeOrder($customerId, $customerId === null ? $guest : null, is_string($checkoutToken) ? $checkoutToken : '',
            $address, $saveAddress, is_string($fingerprint) ? $fingerprint : '', $errors, $created);
        if ($orderId !== null) {
            header('Location: /ordreConfimation?id=' . $orderId, true, 303);
            if ($created) {
                // The redirect goes out first and the e-mail after it, so a slow mail server never holds up the
                // customer (PHP-FPM and LiteSpeed; elsewhere the redirect waits for the mail). The session is saved
                // first, so /ordreConfimation isn't kept waiting on its lock either. The order stands whether or not
                // the mail goes out.
                session_write_close();
                ignore_user_abort(true);
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                } elseif (function_exists('litespeed_finish_request')) {
                    litespeed_finish_request();
                }
                try {
                    if (!sendOrderConfirmation($orderId, $customerId)) {
                        mailLog('the confirmation e-mail for order ' . $orderId . ' was not sent');
                    }
                } catch (Throwable $e) {
                    mailLog('the confirmation e-mail for order ' . $orderId . ' failed: ' . $e->getMessage());
                }
            }
            exit;
        }
    }
}

$items = basketItems();
$code = sessionDiscountCode();
$subtotal = 0.0;
$overStock = false;
foreach ($items as $item) {
    $subtotal += (float)$item['varriantPrice'] * $item['amount'];
    $overStock = $overStock || $item['amount'] > (int)$item['inventoryCount'];
}
$discount = discountFor($code, $items);
$weight = basketWeight($items);
$tooHeavy = $weight > SHIPPING_MAX_GRAMS;
$shipping = shippingFor($code, $weight);
$total = $subtotal - $discount + $shipping;
$message = $_SESSION['checkoutMessage'] ?? null;
unset($_SESSION['checkoutMessage']);
// Only a code that was just accepted is good news (and gets the little "magic dust" animation)
$messageOk = $message === 'Rabatkoden er tilføjet.';
// A guest's form carries a token, so the same guest order can't be placed twice (see placeOrder())
if ($customerId === null && $items) {
    $_SESSION['checkoutToken'] ??= bin2hex(random_bytes(32));
}
$errors = array_values(array_unique($errors));
?>
<!DOCTYPE html>
<html lang="da">
<head>
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/assets/php/header.php'; ?>
    <link rel="stylesheet" href="/assets/css/products.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/assets/css/products.css') ?>">
    <title>Kassen - Veneficia</title>
    <meta name="robots" content="noindex">
</head>
<body>
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/assets/php/navbar.php'; ?>
    <main id="indhold" class="basket-page checkout-page">
        <?php if ($items): ?>
            <ol class="steps">
                <li>Kurv</li>
                <li aria-current="step">Levering</li>
                <li>Bekræftelse</li>
            </ol>
        <?php endif; ?>
        <h1>Kassen</h1>
        <?php if ($errors): ?>
            <?php // The summary takes focus when the page loads (autofocus), so a screen reader reads it out first ?>
            <div class="banner banner--error error-summary" role="alert" tabindex="-1" autofocus>
                <p class="banner__title">Ordren blev ikke sendt</p>
                <ul>
                    <?php foreach ($errors as $error): ?>
                        <li><?= htmlspecialchars($error) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!$items): ?>
            <div class="empty-state">
                <span class="arch-icon"><?= uiIcon('shopping-bag') ?></span>
                <p class="type-title-large">Din kurv er tom</p>
                <p>Find noget, der passer til din praksis.</p>
                <a class="button" href="/products">Se produkterne</a>
            </div>
        <?php else: ?>
            <div class="checkout-layout">
                <aside class="summary" aria-labelledby="din-ordre">
                    <h2 id="din-ordre" class="type-title-large">Din ordre</h2>
                    <table class="data-table order-table">
                        <thead>
                            <tr><th scope="col">Produkt</th><th scope="col" class="num">Pris</th><th scope="col" class="num">Antal</th><th scope="col" class="num">I alt</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <tr>
                                    <td>
                                        <span class="line-name"><?= htmlspecialchars($item['itemName']) ?></span>
                                        <?php if ($item['varriantName'] !== ''): ?>
                                            <br><span class="line-variant"><?= htmlspecialchars($item['varriantName']) ?></span>
                                        <?php endif; ?>
                                        <?php if ($item['amount'] > (int)$item['inventoryCount']): ?>
                                            <br><strong class="line-warning">Kun <?= max(0, (int)$item['inventoryCount']) ?> på lager</strong>
                                        <?php endif; ?>
                                    </td>
                                    <td class="num" data-label="Pris"><?= formatPrice($item['varriantPrice']) ?></td>
                                    <td class="num" data-label="Antal"><?= (int)$item['amount'] ?></td>
                                    <td class="num" data-label="I alt"><?= formatPrice((float)$item['varriantPrice'] * $item['amount']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr><th scope="row" colspan="3">Varer</th><td class="num"><?= formatPrice($subtotal) ?></td></tr>
                            <?php if ($code !== null): ?>
                                <tr><th scope="row" colspan="3">Rabat: <?= htmlspecialchars(describeDiscountCode($code)) ?></th><td class="num">-<?= formatPrice($discount) ?></td></tr>
                            <?php endif; ?>
                            <tr><th scope="row" colspan="3">Fragt - GLS Pakkeshop (<?= htmlspecialchars(number_format($weight / 1000, 1, ',', '.')) ?> kg)</th><td class="num"><?= formatPrice($shipping) ?></td></tr>
                            <tr class="total-row"><th scope="row" colspan="3">Total</th><td class="num"><?= formatPrice($total) ?></td></tr>
                        </tfoot>
                    </table>
                    <p><a href="/basket">Ret kurven</a></p>

                    <div class="discount">
                        <?php if (is_string($message)): ?>
                            <p class="banner <?= $messageOk ? 'banner--success' : 'banner--error' ?>" role="status"><?= htmlspecialchars($message) ?><?php if ($messageOk): ?><span class="magic-dust" aria-hidden="true"></span><?php endif; ?></p>
                        <?php endif; ?>
                        <form class="discount-form" method="post" action="/checkout">
                            <input type="hidden" name="csrfToken" value="<?= htmlspecialchars(csrfToken()) ?>">
                            <?php if ($code === null): ?>
                                <input type="hidden" name="action" value="applyCode">
                                <div class="field">
                                    <label for="discountCode">Rabatkode</label>
                                    <div class="discount-form__row">
                                        <input type="text" id="discountCode" name="discountCode" autocomplete="off" maxlength="100" required>
                                        <button type="submit" class="button--tonal">Brug rabatkode</button>
                                    </div>
                                </div>
                            <?php else: ?>
                                <input type="hidden" name="action" value="removeCode">
                                <?php if ($code['discountType'] === 'product' && $discount <= 0): ?>
                                    <p class="banner">Rabatkoden gælder ikke for varerne i din kurv.</p>
                                <?php endif; ?>
                                <button type="submit" class="button--text">Fjern rabatkode</button>
                            <?php endif; ?>
                        </form>
                    </div>
                </aside>

                <section class="checkout-main" aria-labelledby="levering">
                    <h2 id="levering">Levering</h2>
                    <?php if ($overStock): ?>
                        <p class="banner banner--error">Der er ikke nok på lager af alle varer. <a href="/basket">Ret antallet i kurven</a> før du bestiller.</p>
                    <?php elseif ($tooHeavy): ?>
                        <p class="banner banner--error">Ordren vejer over 20 kg og kan ikke sendes. <a href="/basket">Del den op i flere ordrer</a>.</p>
                    <?php else: ?>
                        <form class="checkout-form form-stack" id="checkout-form" method="post" action="/checkout">
                            <input type="hidden" name="csrfToken" value="<?= htmlspecialchars(csrfToken()) ?>">
                            <input type="hidden" name="basketFingerprint" value="<?= htmlspecialchars(basketFingerprint($items, $code)) ?>">

                            <?php if ($customer !== null): ?>
                                <p class="checkout-customer"><?= htmlspecialchars($customer['firstName'] . ' ' . $customer['lastName']) ?><br><?= htmlspecialchars($customer['email']) ?></p>
                            <?php else: ?>
                                <input type="hidden" name="checkoutToken" value="<?= htmlspecialchars($_SESSION['checkoutToken']) ?>">
                                <p class="checkout-customer">Du handler som gæst. Har du en konto? <a href="/userMgmt/login?next=%2Fcheckout">Log ind</a></p>
                                <div class="field">
                                    <label for="email">E-mail</label>
                                    <input type="email" id="email" name="email" autocomplete="email" maxlength="254" required value="<?= htmlspecialchars($guest['email']) ?>">
                                </div>
                                <div class="field">
                                    <label for="firstName">Fornavn</label>
                                    <input type="text" id="firstName" name="firstName" autocomplete="given-name" maxlength="100" required value="<?= htmlspecialchars($guest['firstName']) ?>">
                                </div>
                                <div class="field">
                                    <label for="lastName">Efternavn</label>
                                    <input type="text" id="lastName" name="lastName" autocomplete="family-name" maxlength="100" required value="<?= htmlspecialchars($guest['lastName']) ?>">
                                </div>
                            <?php endif; ?>

                            <div class="field">
                                <label for="addressLine">Adresse</label>
                                <input type="text" id="addressLine" name="addressLine" autocomplete="street-address" maxlength="255" required value="<?= htmlspecialchars($address['addressLine']) ?>">
                            </div>
                            <div class="field">
                                <label for="addressPostalCode">Postnummer</label>
                                <input type="text" id="addressPostalCode" name="addressPostalCode" autocomplete="postal-code" inputmode="numeric" maxlength="20" required value="<?= htmlspecialchars($address['addressPostalCode']) ?>">
                            </div>
                            <div class="field">
                                <label for="addressCity">By</label>
                                <input type="text" id="addressCity" name="addressCity" autocomplete="address-level2" maxlength="100" required value="<?= htmlspecialchars($address['addressCity']) ?>">
                            </div>

                            <div>
                                <?php if ($customer !== null): ?>
                                    <label><input type="checkbox" name="saveAddress" value="1" <?= $saveAddress ? 'checked' : '' ?>> Gem adressen til næste gang</label>
                                <?php endif; ?>
                                <label><input type="checkbox" name="acceptTerms" value="1" required> Jeg accepterer <a href="/legal/terms">handelsbetingelserne</a></label>
                            </div>

                            <p class="checkout-total"><span>Total</span> <span><?= formatPrice($total) ?></span></p>
                            <button type="submit" class="button--large button--block" id="order-button">Bestil og betal</button>
                        </form>
                        <?php // Phones: the total and the button stay in reach until the real button is in sight (assets/js/site.js) ?>
                        <div class="buy-bar" data-sticky-for="order-button" hidden>
                            <p class="buy-bar__info"><span class="buy-bar__name">Total</span> <span class="buy-bar__price"><?= formatPrice($total) ?></span></p>
                            <button type="submit" form="checkout-form">Bestil og betal</button>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        <?php endif; ?>
    </main>
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/assets/php/footer.php'; ?>
</body>
</html>
