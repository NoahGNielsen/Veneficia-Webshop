<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/assets/php/session.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/assets/php/rateLimit.php';
startSession();

if (currentEmployee() !== null) {
    header('Location: /admin/');
    exit;
}

$error = '';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // An array (username[]=...) counts as empty instead of crashing trim()
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';

    if (!checkCsrf($_POST['csrfToken'] ?? null)) {
        $error = 'Siden var udløbet. Prøv igen.';
    } elseif (loginRateLimited('employee', $username)) {
        // Checked before the password, so guessing stops working even with the right one
        $error = 'For mange forkerte forsøg. Vent 15 minutter og prøv igen.';
    } else {
        $stmt = getDb()->prepare('SELECT employeeID, passwordHash FROM VeneficiaEmployees WHERE employeeUsername = ?');
        $stmt->execute([$username]);
        $employee = $stmt->fetch();

        if ($employee && password_verify($password, $employee['passwordHash'])) {
            if (password_needs_rehash($employee['passwordHash'], PASSWORD_DEFAULT)) {
                getDb()->prepare('UPDATE VeneficiaEmployees SET passwordHash = ? WHERE employeeID = ?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $employee['employeeID']]);
            }
            loginSucceeded('employee', $username);
            loginEmployee((int)$employee['employeeID']);
            header('Location: /admin/');
            exit;
        }

        // Hash anyway when the username is unknown, so the response time doesn't reveal which usernames exist
        if (!$employee) {
            password_hash($password, PASSWORD_DEFAULT);
        }
        loginFailed('employee', $username);
        $error = 'Forkert brugernavn eller adgangskode.';
    }
}
?>
<!DOCTYPE html>
<html lang="da">
<head>
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/assets/php/header.php'; ?>
    <link rel="stylesheet" href="/assets/css/usermgnt.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/assets/css/usermgnt.css') ?>">
    <title>Medarbejderlogin - Veneficia</title>
    <meta name="robots" content="noindex">
</head>
<body>
    <main class="auth-page">
        <a class="auth-brand" href="/"><img src="<?= htmlspecialchars($headerVersion('/assets/images/logo.svg')) ?>" alt="Veneficia" width="128" height="162"></a>
        <form class="auth-form" method="post" action="/admin/login">
            <h1>Medarbejderlogin</h1>
            <?php if ($error !== ''): ?>
                <p class="auth-error" role="alert"><?= htmlspecialchars($error) ?></p>
            <?php endif; ?>
            <input type="hidden" name="csrfToken" value="<?= htmlspecialchars(csrfToken()) ?>">

            <label for="username">Brugernavn</label>
            <input type="text" id="username" name="username" autocomplete="username" maxlength="100" required value="<?= htmlspecialchars($username) ?>">

            <label for="password">Adgangskode</label>
            <input type="password" id="password" name="password" autocomplete="current-password" required>

            <button type="submit">Log ind</button>
        </form>
    </main>
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/assets/php/footer.php'; ?>
</body>
</html>
