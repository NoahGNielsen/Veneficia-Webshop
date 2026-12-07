<?php
// Counts failed attempts (wrong passwords, wrong discount codes) in VeneficiaRateLimits, so they can't be guessed by
// trying thousands. Unlike a counter in the session, it can't be reset by dropping the cookie or logging in again.
// Only a hash of each key is stored (never the raw email or IP), and rows are deleted after RATE_LIMIT_KEEP seconds.
require_once __DIR__ . '/db.php';

const RATE_LIMIT_KEEP = 86400; // longer than any window used with rateLimited()

function rateLimitKey(string $key): string
{
    return hash('sha256', $key);
}

// True when $key has $max or more hits within the last $window seconds
function rateLimited(string $key, int $max, int $window): bool
{
    $stmt = getDb()->prepare('SELECT COUNT(*) FROM VeneficiaRateLimits WHERE limitKey = ? AND hitAt > DATE_SUB(NOW(), INTERVAL ? SECOND)');
    $stmt->execute([rateLimitKey($key), $window]);
    return (int)$stmt->fetchColumn() >= $max;
}

// Records one failed attempt for each key
function rateLimitHit(string ...$keys): void
{
    if (!$keys) {
        return;
    }
    getDb()->prepare('INSERT INTO VeneficiaRateLimits (limitKey) VALUES ' . implode(',', array_fill(0, count($keys), '(?)')))
        ->execute(array_map('rateLimitKey', $keys));
    // Old rows are cleaned up now and then instead of on every request
    if (random_int(1, 100) === 1) {
        getDb()->prepare('DELETE FROM VeneficiaRateLimits WHERE hitAt <= DATE_SUB(NOW(), INTERVAL ? SECOND)')->execute([RATE_LIMIT_KEEP]);
    }
}

// Forgets the failed attempts for $key, e.g. an account's after a successful login
function rateLimitClear(string $key): void
{
    getDb()->prepare('DELETE FROM VeneficiaRateLimits WHERE limitKey = ?')->execute([rateLimitKey($key)]);
}

// The visitor's IP for rate limiting. REMOTE_ADDR, not X-Forwarded-For, since the client can write anything there.
function rateLimitIp(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

// Login throttling shared by the customer and employee logins. $kind keeps the two apart ('customer' or 'employee').
const LOGIN_MAX_PER_ACCOUNT = 10; // failed logins for one account...
const LOGIN_MAX_PER_IP = 50;      // ...or from one IP (higher, since a school or office shares one)...
const LOGIN_WINDOW = 900;         // ...within 15 minutes

function loginKeys(string $kind, string $account): array
{
    return ["login:$kind:account:" . mb_strtolower($account), "login:$kind:ip:" . rateLimitIp()];
}

function loginRateLimited(string $kind, string $account): bool
{
    [$accountKey, $ipKey] = loginKeys($kind, $account);
    return rateLimited($accountKey, LOGIN_MAX_PER_ACCOUNT, LOGIN_WINDOW) || rateLimited($ipKey, LOGIN_MAX_PER_IP, LOGIN_WINDOW);
}

function loginFailed(string $kind, string $account): void
{
    rateLimitHit(...loginKeys($kind, $account));
}

// Only the account's count is cleared. The IP's stays, so logging in to your own account doesn't reset the count for
// guesses at other accounts.
function loginSucceeded(string $kind, string $account): void
{
    rateLimitClear(loginKeys($kind, $account)[0]);
}
