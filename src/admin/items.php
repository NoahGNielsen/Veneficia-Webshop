<?php
// Items: the catalogue. Ticked items can be deleted with "Slet varer", which first asks in a dialog (how many, their
// names, Annuller; above ITEMS_TYPED_CONFIRM_ABOVE items the number must be typed too). Deleting is a soft delete
// (VeneficiaItems.deletedAt): the item vanishes from the shop, basket, checkout and sitemaps but keeps every row, so a
// toast offers "Fortryd" at once, and /admin/items?vis=slettede lists the deleted items with Gendan (per row, ticked or
// all) and a separate "Slet permanent". Every action is a POST with CSRF that redirects afterwards, and the updates
// only touch items still in the state the page showed, so a double click or a resent form changes nothing twice.
// assets/js/adminItems.js makes the dialog modal and the toast close itself; without it the server shows the same
// dialog as a step of its own.
require_once $_SERVER['DOCUMENT_ROOT'] . '/assets/php/session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/assets/php/sitemapProducts.php';
$employee = requireEmployee();

const ITEMS_TYPED_CONFIRM_ABOVE = 5; // more items than this and the dialog asks for the number to be typed
const ITEMS_MAX_PER_ACTION = 500;
const ITEMS_TOAST_NAMES = 3; // names in the toast, the rest as "og 4 andre"

$db = getDb();
$showDeleted = ($_GET['vis'] ?? '') === 'slettede';
$listUrl = '/admin/items' . ($showDeleted ? '?vis=slettede' : '');

// The ticked ids (ids[]) as unique positive ints, or the one in $single
function postedItemIds(mixed $single = null): array
{
    $posted = $single !== null ? [$single] : (is_array($_POST['ids'] ?? null) ? $_POST['ids'] : []);
    $ids = [];
    foreach (array_slice($posted, 0, ITEMS_MAX_PER_ACTION) as $id) {
        if (is_string($id) && ctype_digit($id) && (int)$id > 0) {
            $ids[(int)$id] = true;
        }
    }
    return array_keys($ids);
}

// [itemId => itemName] of those of $ids that are deleted ($deleted) or live, by name
function itemNamesIn(PDO $db, array $ids, bool $deleted): array
{
    if (!$ids) {
        return [];
    }
    $stmt = $db->prepare(
        'SELECT itemId, itemName FROM VeneficiaItems WHERE itemId IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
         AND deletedAt IS ' . ($deleted ? 'NOT NULL' : 'NULL') . ' ORDER BY itemName'
    );
    $stmt->execute($ids);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

// "Midnight stone, Rosenkvarts og Salvie" or "Midnight stone, Rosenkvarts, Salvie og 4 andre"
function itemNameList(array $names): string
{
    $names = array_values($names);
    if (count($names) > ITEMS_TOAST_NAMES) {
        $rest = count($names) - ITEMS_TOAST_NAMES;
        return implode(', ', array_slice($names, 0, ITEMS_TOAST_NAMES)) . ' og ' . $rest . ($rest === 1 ? ' anden' : ' andre');
    }
    return count($names) > 1 ? implode(', ', array_slice($names, 0, -1)) . ' og ' . end($names) : (string)($names[0] ?? '');
}

function itemCountText(int $count): string
{
    return $count === 1 ? '1 vare' : $count . ' varer';
}

// The toast shown once after the redirect: a message and, after a delete, the ids "Fortryd" restores
function setItemsToast(string $message, array $undoIds = []): void
{
    $_SESSION['itemsToast'] = ['message' => $message, 'undo' => array_values($undoIds)];
}

// Ids of the items whose variants are in an order or a return, which can never be deleted permanently
function itemsInOrders(PDO $db, array $ids): array
{
    if (!$ids) {
        return [];
    }
    $stmt = $db->prepare(
        'SELECT DISTINCT v.itemId FROM VeneficiaItemVariants v
         WHERE v.itemId IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
           AND (EXISTS (SELECT 1 FROM VeneficiaOrdreItems o WHERE o.itemVariantId = v.itemVariantId)
                OR EXISTS (SELECT 1 FROM VeneficiaOrdreReturns r WHERE r.itemVariantId = v.itemVariantId))'
    );
    $stmt->execute($ids);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

// Deletes a soft-deleted item for good: its variants, tags, discount codes, basket and wishlist lines go with it
// (ON DELETE CASCADE), and so do the stock adjustments in the warehouse log and the images only it uses (rows and
// files). An item in an order or a return stays, as the orders must keep their lines. Returns an error or null.
function purgeItem(PDO $db, int $itemId, ?string &$name): ?string
{
    $db->beginTransaction();
    try {
        $stmt = $db->prepare('SELECT itemName FROM VeneficiaItems WHERE itemId = ? AND deletedAt IS NOT NULL FOR UPDATE');
        $stmt->execute([$itemId]);
        $name = $stmt->fetchColumn();
        if ($name === false) {
            $db->rollBack();
            return 'Varen findes ikke længere blandt de slettede varer.';
        }
        if (itemsInOrders($db, [$itemId])) {
            $db->rollBack();
            return $name . ' er med i en ordre, så den kan ikke slettes permanent. Den forbliver skjult i butikken.';
        }

        $stmt = $db->prepare(
            'SELECT a.attachmentId, a.fileUrl FROM VeneficiaItemAttachments ia
             JOIN VeneficiaAttachments a ON a.attachmentId = ia.attachmentId
             WHERE ia.itemId = ?
               AND NOT EXISTS (SELECT 1 FROM VeneficiaItemAttachments o WHERE o.attachmentId = ia.attachmentId AND o.itemId <> ia.itemId)'
        );
        $stmt->execute([$itemId]);
        $images = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        if ($images) {
            $db->prepare('DELETE FROM VeneficiaAttachments WHERE attachmentId IN (' . implode(',', array_fill(0, count($images), '?')) . ')')
                ->execute(array_keys($images));
        }
        $db->prepare('DELETE w FROM VeneficiaWarehouseLog w JOIN VeneficiaItemVariants v ON v.itemVariantId = w.itemVariantId WHERE v.itemId = ?')
            ->execute([$itemId]);
        // The default variant points back at the item's own variants, so it is cleared before they cascade away
        $db->prepare('UPDATE VeneficiaItems SET itemDefaultVariant = NULL WHERE itemId = ?')->execute([$itemId]);
        $db->prepare('DELETE FROM VeneficiaItems WHERE itemId = ? AND deletedAt IS NOT NULL')->execute([$itemId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        // 23000: a foreign key still points at a variant (an order placed at the same moment)
        if ($e instanceof PDOException && $e->getCode() === '23000') {
            return ($name ?: 'Varen') . ' bruges stadig et sted, så den kan ikke slettes permanent.';
        }
        throw $e;
    }

    // Files only after the commit, so a rollback never leaves rows without their image. Only our own upload names.
    foreach ($images as $url) {
        if (preg_match('~^/uploads/items/[A-Za-z0-9]+\.[a-z0-9]+$~', $url)) {
            @unlink($_SERVER['DOCUMENT_ROOT'] . $url);
        }
    }
    return null;
}

$errors = [];
$confirmNames = null; // [itemId => name] when the server shows the delete dialog (no JavaScript, or a wrong number)

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    if (isset($_POST['restoreOne'])) {
        [$action, $ids] = ['restore', postedItemIds($_POST['restoreOne'])];
    } elseif (isset($_POST['purgeOne'])) {
        [$action, $ids] = ['purge', postedItemIds($_POST['purgeOne'])];
    } else {
        $ids = postedItemIds();
    }

    if (!checkCsrf($_POST['csrfToken'] ?? null)) {
        $errors[] = 'Siden var udløbet. Prøv igen.';
    } elseif ($action === 'delete' || $action === 'deleteConfirmed') {
        $names = itemNamesIn($db, $ids, false);
        $typed = is_string($_POST['confirmCount'] ?? null) ? trim($_POST['confirmCount']) : '';
        $needsTyped = count($names) > ITEMS_TYPED_CONFIRM_ABOVE;
        if (!$ids) {
            $errors[] = 'Vælg de varer, der skal slettes.';
        } elseif (!$names) {
            // Already deleted: the second click of a double click, or another tab
            setItemsToast('Varerne var allerede slettet.');
            header('Location: /admin/items', true, 303);
            exit;
        } elseif ($action === 'delete' || ($needsTyped && $typed !== (string)count($names))) {
            if ($action === 'deleteConfirmed') {
                $errors[] = 'Skriv antallet af varer (' . count($names) . ') for at bekræfte.';
            }
            $confirmNames = $names;
        } else {
            $stmt = $db->prepare(
                'UPDATE VeneficiaItems SET deletedAt = NOW(), deletedBy = ?
                 WHERE deletedAt IS NULL AND itemId IN (' . implode(',', array_fill(0, count($names), '?')) . ')'
            );
            $stmt->execute([(int)$employee['employeeID'], ...array_keys($names)]);
            updateProductSitemap($db);
            setItemsToast(itemCountText(count($names)) . ' slettet: ' . itemNameList($names) . '.', array_keys($names));
            header('Location: /admin/items', true, 303);
            exit;
        }
    } elseif ($action === 'restore' || $action === 'restoreAll') {
        // The same rows come back (no copies), and only the ones still deleted, so restoring twice does nothing
        $names = $action === 'restoreAll'
            ? $db->query('SELECT itemId, itemName FROM VeneficiaItems WHERE deletedAt IS NOT NULL ORDER BY itemName')->fetchAll(PDO::FETCH_KEY_PAIR)
            : itemNamesIn($db, $ids, true);
        if (!$names) {
            setItemsToast($ids || $action === 'restoreAll' ? 'Varerne var allerede gendannet.' : 'Vælg de varer, der skal gendannes.');
        } else {
            $db->prepare(
                'UPDATE VeneficiaItems SET deletedAt = NULL, deletedBy = NULL
                 WHERE deletedAt IS NOT NULL AND itemId IN (' . implode(',', array_fill(0, count($names), '?')) . ')'
            )->execute(array_keys($names));
            updateProductSitemap($db);
            setItemsToast(itemCountText(count($names)) . ' gendannet: ' . itemNameList($names) . '.');
        }
        header('Location: ' . $listUrl, true, 303);
        exit;
    } elseif ($action === 'purge' && count($ids) === 1) {
        $name = null;
        $error = purgeItem($db, $ids[0], $name);
        setItemsToast($error ?? $name . ' er slettet permanent.');
        header('Location: /admin/items?vis=slettede', true, 303);
        exit;
    } else {
        $errors[] = 'Ukendt handling.';
    }
}

$toast = $_SESSION['itemsToast'] ?? null;
unset($_SESSION['itemsToast']);
if (!is_array($toast)) {
    $toast = null;
}

$deletedCount = (int)$db->query('SELECT COUNT(*) FROM VeneficiaItems WHERE deletedAt IS NOT NULL')->fetchColumn();
if ($showDeleted) {
    $items = $db->query(
        'SELECT i.itemId, i.itemName, i.deletedAt, e.employeeUsername
         FROM VeneficiaItems i LEFT JOIN VeneficiaEmployees e ON e.employeeID = i.deletedBy
         WHERE i.deletedAt IS NOT NULL ORDER BY i.deletedAt DESC, i.itemId DESC'
    )->fetchAll();
    $ids = array_map('intval', array_column($items, 'itemId'));
    $inOrders = array_flip(itemsInOrders($db, $ids));
    // File status: how many images each has and whether the files are still on the server
    $images = [];
    if ($ids) {
        $stmt = $db->prepare(
            'SELECT ia.itemId, a.fileUrl FROM VeneficiaItemAttachments ia JOIN VeneficiaAttachments a ON a.attachmentId = ia.attachmentId
             WHERE ia.itemId IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $row) {
            $file = $_SERVER['DOCUMENT_ROOT'] . $row['fileUrl'];
            $images[(int)$row['itemId']]['count'] = ($images[(int)$row['itemId']]['count'] ?? 0) + 1;
            $images[(int)$row['itemId']]['missing'] = ($images[(int)$row['itemId']]['missing'] ?? 0)
                + (str_starts_with($row['fileUrl'], '/uploads/') && is_file($file) ? 0 : 1);
        }
    }
} else {
    $items = $db->query(
        'SELECT i.itemId, i.itemName, COUNT(v.itemVariantId) AS variantCount, MIN(v.varriantPrice) AS minPrice, SUM(v.inventoryCount) AS stock
         FROM VeneficiaItems i LEFT JOIN VeneficiaItemVariants v ON v.itemId = i.itemId
         WHERE i.deletedAt IS NULL
         GROUP BY i.itemId ORDER BY i.itemId DESC'
    )->fetchAll();
}
$addedId = filter_var($_GET['added'] ?? null, FILTER_VALIDATE_INT);
$added = $addedId && !$showDeleted ? array_column($items, 'itemName', 'itemId')[$addedId] ?? null : null;
$checked = $confirmNames ?? [];
?>
<!DOCTYPE html>
<html lang="da">
<head>
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/assets/php/header.php'; ?>
    <link rel="stylesheet" href="/assets/css/admin.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/assets/css/admin.css') ?>">
    <script src="/assets/js/confirm.js?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/assets/js/confirm.js') ?>" defer></script>
    <script src="/assets/js/adminItems.js?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/assets/js/adminItems.js') ?>" defer></script>
    <title><?= $showDeleted ? 'Slettede varer' : 'Varer' ?> - Veneficia admin</title>
    <meta name="robots" content="noindex">
</head>
<body>
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/assets/php/adminBar.php'; ?>
    <main id="indhold" class="admin-page admin-list">
        <div class="admin-list-head">
            <h1><?= $showDeleted ? 'Slettede varer' : 'Varer' ?></h1>
            <?php if ($showDeleted): ?>
                <a href="/admin/items"><?= uiIcon('chevron-left', 'icon--20') ?>Alle varer</a>
            <?php else: ?>
                <a class="button" href="/admin/item"><?= uiIcon('add', 'icon--20') ?>Ny vare</a>
            <?php endif; ?>
        </div>
        <?php if (!$showDeleted): ?>
            <nav aria-label="Visning">
                <a class="chip" href="/admin/items?vis=slettede"><?= uiIcon('delete', 'icon--20') ?>Slettede varer <span class="chip__count">(<?= $deletedCount ?>)</span></a>
            </nav>
        <?php endif; ?>
        <?php if ($added !== null): ?>
            <p class="admin-success" role="status"><?= htmlspecialchars($added) ?> er tilføjet.</p>
        <?php endif; ?>
        <?php foreach ($errors as $error): ?>
            <p class="auth-error" role="alert"><?= htmlspecialchars($error) ?></p>
        <?php endforeach; ?>

        <?php if ($showDeleted): ?>
            <?php if (!$items): ?>
                <p>Der er ingen slettede varer.</p>
            <?php else: ?>
                <p class="admin-filter-note text-muted">Slettede varer er skjult i butikken, kurven og kassen. Gendan bringer den samme vare tilbage med varianter, billeder og tags.</p>
                <form id="deleted-form" class="items-form" method="post" action="/admin/items?vis=slettede">
                    <input type="hidden" name="csrfToken" value="<?= htmlspecialchars(csrfToken()) ?>">
                    <div class="items-toolbar">
                        <button type="submit" class="button--tonal" name="action" value="restore" data-needs-selection>Gendan valgte<span data-selection-count></span></button>
                        <button type="submit" class="button--outlined" name="action" value="restoreAll" data-confirm="Gendan alle <?= $deletedCount ?> slettede varer? De vises i butikken igen.">Gendan alle (<?= $deletedCount ?>)</button>
                    </div>
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th class="items-select"><input type="checkbox" data-select-all aria-label="Vælg alle slettede varer" hidden></th>
                                <th>Navn</th><th>Slettet</th><th>Filer</th><th>Butik</th><th><span class="visually-hidden">Handlinger</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $item): ?>
                                <?php
                                $id = (int)$item['itemId'];
                                $name = htmlspecialchars($item['itemName']);
                                $files = $images[$id] ?? ['count' => 0, 'missing' => 0];
                                ?>
                                <tr>
                                    <td class="items-select"><input type="checkbox" name="ids[]" value="<?= $id ?>" data-name="<?= $name ?>" aria-label="Vælg <?= $name ?>"></td>
                                    <td><a href="/admin/item?id=<?= $id ?>"><?= $name ?></a></td>
                                    <td class="nowrap">
                                        <time datetime="<?= htmlspecialchars(date('c', strtotime($item['deletedAt']))) ?>"><?= htmlspecialchars(date('d-m-Y H:i', strtotime($item['deletedAt']))) ?></time>
                                        <?php if ($item['employeeUsername'] !== null): ?><br><span class="text-muted">af <?= htmlspecialchars($item['employeeUsername']) ?></span><?php endif; ?>
                                    </td>
                                    <td class="nowrap">
                                        <?php if ($files['count'] === 0): ?>
                                            <span class="text-muted">Ingen billeder</span>
                                        <?php elseif ($files['missing'] > 0): ?>
                                            <span class="status status--soldout"><?= $files['missing'] ?> af <?= $files['count'] ?> mangler</span>
                                        <?php else: ?>
                                            <?= $files['count'] === 1 ? '1 billede' : $files['count'] . ' billeder' ?>, i orden
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="status status--hidden">Skjult</span></td>
                                    <td class="admin-table__action">
                                        <button type="submit" class="button--tonal items-row-button" name="restoreOne" value="<?= $id ?>" aria-label="Gendan <?= $name ?>">Gendan</button>
                                        <?php if (isset($inOrders[$id])): ?>
                                            <span class="text-muted items-purge-note">I ordrer, kan ikke slettes permanent</span>
                                        <?php else: ?>
                                            <button type="submit" class="button--danger-outlined items-row-button" name="purgeOne" value="<?= $id ?>" aria-label="Slet <?= $name ?> permanent"
                                                    data-confirm="Slet <?= $name ?> permanent? Varianter, tags, billeder og rabatkoder til varen slettes også. Det kan ikke fortrydes.">Slet permanent</button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </form>
            <?php endif; ?>
        <?php elseif (!$items): ?>
            <p>Der er ingen varer endnu.</p>
        <?php else: ?>
            <form id="items-form" class="items-form" method="post" action="/admin/items">
                <input type="hidden" name="csrfToken" value="<?= htmlspecialchars(csrfToken()) ?>">
                <div class="items-toolbar">
                    <button type="submit" class="button--danger-outlined" name="action" value="delete" data-needs-selection data-delete-open><?= uiIcon('delete', 'icon--20') ?>Slet varer<span data-selection-count></span></button>
                </div>
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th class="items-select"><input type="checkbox" data-select-all aria-label="Vælg alle varer" hidden></th>
                            <th class="num">ID</th><th>Navn</th><th class="num">Varianter</th><th class="num">Fra pris</th><th class="num">På lager</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                            <?php $id = (int)$item['itemId']; $name = htmlspecialchars($item['itemName']); ?>
                            <tr class="admin-row">
                                <td class="items-select"><input type="checkbox" name="ids[]" value="<?= $id ?>" data-name="<?= $name ?>" aria-label="Vælg <?= $name ?>"<?= isset($checked[$id]) ? ' checked' : '' ?>></td>
                                <td class="num"><?= $id ?></td>
                                <td><a href="/admin/item?id=<?= $id ?>"><?= $name ?></a></td>
                                <td class="num"><?= (int)$item['variantCount'] ?></td>
                                <td class="num"><?= $item['minPrice'] === null ? '-' : number_format((float)$item['minPrice'], 2, ',', '.') . ' kr.' ?></td>
                                <td class="num"><?= (int)$item['stock'] > 0 ? (int)$item['stock'] : '<span class="status status--soldout">Udsolgt</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </form>

            <?php // The confirmation. adminItems.js fills it from the ticked rows and opens it as a modal; without
                  // JavaScript the server shows it (open) after "Slet varer", with the ticked rows kept. ?>
            <?php $confirmCount = count($confirmNames ?? []); ?>
            <dialog class="dialog" id="delete-dialog" aria-labelledby="delete-dialog-title" aria-describedby="delete-dialog-text"
                    data-typed-above="<?= ITEMS_TYPED_CONFIRM_ABOVE ?>"<?= $confirmNames !== null ? ' open' : '' ?>>
                <h2 id="delete-dialog-title" class="type-title-large" data-dialog-title>Slet <?= htmlspecialchars(itemCountText($confirmCount)) ?>?</h2>
                <p id="delete-dialog-text">Varerne skjules i butikken og flyttes til Slettede varer, hvor de kan gendannes.</p>
                <ul class="delete-dialog__list" data-dialog-list>
                    <?php foreach ($confirmNames ?? [] as $name): ?>
                        <li><?= htmlspecialchars($name) ?></li>
                    <?php endforeach; ?>
                </ul>
                <div class="field" data-typed<?= $confirmCount > ITEMS_TYPED_CONFIRM_ABOVE ? '' : ' hidden' ?>>
                    <label for="confirm-count">Du sletter mere end <?= ITEMS_TYPED_CONFIRM_ABOVE ?> varer. Skriv antallet (<span data-typed-count><?= $confirmCount ?></span>) for at bekræfte</label>
                    <input id="confirm-count" form="items-form" name="confirmCount" inputmode="numeric" autocomplete="off"
                           <?= $confirmCount > ITEMS_TYPED_CONFIRM_ABOVE ? 'required' : 'disabled' ?>>
                </div>
                <div class="dialog__actions">
                    <a class="button button--text" href="/admin/items" data-dialog-cancel>Annuller</a>
                    <button type="submit" form="items-form" class="button--danger" name="action" value="deleteConfirmed" data-dialog-confirm>Slet varer</button>
                </div>
            </dialog>
        <?php endif; ?>

        <?php if ($toast !== null): ?>
            <div class="toast" role="status" data-toast>
                <p class="toast__text"><?= htmlspecialchars((string)$toast['message']) ?></p>
                <?php if ($toast['undo']): ?>
                    <form class="toast__form" method="post" action="/admin/items">
                        <input type="hidden" name="csrfToken" value="<?= htmlspecialchars(csrfToken()) ?>">
                        <?php foreach ($toast['undo'] as $undoId): ?>
                            <input type="hidden" name="ids[]" value="<?= (int)$undoId ?>">
                        <?php endforeach; ?>
                        <button type="submit" class="button--text" name="action" value="restore">Fortryd</button>
                    </form>
                <?php endif; ?>
                <button type="button" class="icon-button toast__close" aria-label="Luk beskeden" data-toast-close hidden><?= uiIcon('close', 'icon--20') ?></button>
            </div>
        <?php endif; ?>
    </main>
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/assets/php/footer.php'; ?>
</body>
</html>
