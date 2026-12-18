<?php
/* Shared helpers for the Mohammadia API (Hostinger, PHP 7.4+ / 8.x, MySQL or MariaDB). */
declare(strict_types=1);

if (!is_file(__DIR__ . '/config.php')) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['code' => 'internal', 'message' => 'api/config.php is missing: copy config.sample.php to config.php and fill it in']]);
    exit;
}
require __DIR__ . '/config.php';
ini_set('serialize_precision', '-1');   // numbers come back exactly as they were saved

const SESSION_COOKIE = 'mh_sess';
const SESSION_DAYS = 60;

/* The logins: Shop, Bank and Sunnah (the old Employee login is switched off). The emails are only internal names (the login page never shows them);
   they match the role lists already inside the two apps. */
const ACCOUNTS = [
    'shop'     => ['email' => 'muhammadiafinance+admin@gmail.com',    'label' => 'Shop'],
    'bank'     => ['email' => 'muhammadiafinance+bank@gmail.com',     'label' => 'Bank'],
    'sunnah'   => ['email' => 'muhammadiafinance+sunnah@gmail.com',   'label' => 'Sunnah'],
];

function pdo(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

function now_ms(): int { return (int) floor(microtime(true) * 1000); }

function out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

function fail(string $code, string $message, int $status): void
{
    out(['error' => ['code' => $code, 'message' => $message]], $status);
}

/* Only JSON POSTs from the app itself (a form on another site cannot send these headers). */
function read_request(): object
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('invalid-argument', 'POST only', 405);
    if (($_SERVER['HTTP_X_APP'] ?? '') !== 'mohammadia') fail('permission-denied', 'Bad request origin', 403);
    $raw = file_get_contents('php://input');
    $j = json_decode($raw === false ? '' : $raw);
    if (!is_object($j)) fail('invalid-argument', 'JSON body expected', 400);
    return $j;
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

function set_session_cookie(string $value, int $expires): void
{
    setcookie(SESSION_COOKIE, $value, [
        'expires' => $expires, 'path' => '/', 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

/* The signed-in user, or null. Sessions slide: every visit keeps the login for another SESSION_DAYS. */
function current_user(): ?array
{
    static $done = false, $user = null;
    if ($done) return $user;
    $done = true;
    $tok = $_COOKIE[SESSION_COOKIE] ?? '';
    if (!is_string($tok) || strlen($tok) < 32) return null;
    $st = pdo()->prepare('SELECT s.id sid, s.last_seen, u.id, u.account, u.email, u.pw_changed_ms
        FROM auth_sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ? AND s.expires_at > ?');
    $st->execute([hash('sha256', $tok), time()]);
    $row = $st->fetch();
    if (!$row || !isset(ACCOUNTS[$row['account']])) return null;   // a switched-off login (Employee) is signed out
    if (time() - (int) $row['last_seen'] > 3600) {
        $exp = time() + SESSION_DAYS * 86400;
        pdo()->prepare('UPDATE auth_sessions SET last_seen = ?, expires_at = ? WHERE id = ?')->execute([time(), $exp, $row['sid']]);
        set_session_cookie($tok, $exp);
    }
    $user = $row;
    return $user;
}

function public_user(array $u): array
{
    return ['uid' => 'u' . $u['id'], 'email' => $u['email'], 'role' => $u['account'], 'pwAt' => (int) $u['pw_changed_ms']];
}

/* ---------- who may touch which data (same as the old Firestore rules) ---------- */
const ROOT = 'mohammadia_library/main_db';

/* $col = collection path, $id = document id. $what = read | write | delete */
function allowed(string $account, string $col, string $id, string $what): bool
{
    $shopStaff = in_array($account, ['shop', 'employee'], true);
    if ($col === 'mohammadia_library') {
        return $id === 'main_db' && $shopStaff && $what !== 'delete';
    }
    // the Sunnah app keeps everything in one document: users/sunnah
    if ($col === 'users') return $account === 'sunnah' && $id === 'sunnah' && $what !== 'delete';
    if (strpos($col, ROOT . '/') !== 0) return false;
    $sub = substr($col, strlen(ROOT) + 1);
    if (strpos($sub, '/') !== false) return false;          // nothing deeper than one level
    switch ($sub) {
        case 'sales':
        case 'warranty':
            return $shopStaff && ($what !== 'delete' || $account === 'shop');
        case 'sessions':
            return $shopStaff;
        case 'hisab_daily':
        case 'hisab_daily_trash':
        case 'sm_months':
        case 'sm_config':
            return $account === 'shop';
        case 'hisab_dbbl':
        case 'hisab_dbbl_trash':
            return $account === 'bank';
    }
    return false;
}

/* "a/b/c/d" -> ['a/b/c', 'd'] for a document path; checks the shape. */
function split_doc(string $path): array
{
    $s = explode('/', $path);
    if (count($s) < 2 || count($s) % 2 !== 0) fail('invalid-argument', 'Bad document path', 400);
    foreach ($s as $seg) if ($seg === '' || strlen($seg) > 190) fail('invalid-argument', 'Bad document path', 400);
    $id = array_pop($s);
    return [implode('/', $s), $id];
}
function check_col(string $path): string
{
    $s = explode('/', $path);
    if (count($s) % 2 !== 1) fail('invalid-argument', 'Bad collection path', 400);
    foreach ($s as $seg) if ($seg === '' || strlen($seg) > 190) fail('invalid-argument', 'Bad collection path', 400);
    return $path;
}

function client_ip(): string { return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }
