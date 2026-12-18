<?php
/* SMS through Alpha SMS (sms.net.bd). The API key stays here on the server: the app never sees it.
   config.php:  const SMS_API_KEY = '...';   const SMS_SENDER_ID = '';   (empty = non-masking)
   Optional:    const SMS_DAILY_LIMIT = 300;  const SMS_SEND_URL / SMS_BALANCE_URL (only if Alpha changes them) */
declare(strict_types=1);
require __DIR__ . '/lib.php';

$req = read_request();
$action = (string) ($req->action ?? '');

const SMS_KINDS = ['due', 'sale', 'receive', 'remind', 'test'];
const SMS_DEFAULTS = ['due' => false, 'sale' => false, 'receive' => false, 'lang' => 'en'];

function sms_key(): string { return defined('SMS_API_KEY') ? trim((string) SMS_API_KEY) : ''; }
function sms_sender(): string { return defined('SMS_SENDER_ID') ? trim((string) SMS_SENDER_ID) : ''; }
function sms_limit(): int { return defined('SMS_DAILY_LIMIT') ? max(1, (int) SMS_DAILY_LIMIT) : 300; }
function sms_url(string $which): string
{
    if ($which === 'send') return defined('SMS_SEND_URL') ? (string) SMS_SEND_URL : 'https://api.sms.net.bd/sendsms';
    return defined('SMS_BALANCE_URL') ? (string) SMS_BALANCE_URL : 'https://api.sms.net.bd/user/balance/';
}

function sms_tables(): void
{
    pdo()->exec("CREATE TABLE IF NOT EXISTS sms_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        at_ms BIGINT NOT NULL,
        account VARCHAR(20) NOT NULL,
        kind VARCHAR(20) NOT NULL,
        phone VARCHAR(20) NOT NULL,
        name VARCHAR(190) NOT NULL DEFAULT '',
        msg TEXT NOT NULL,
        ok TINYINT(1) NOT NULL DEFAULT 0,
        result VARCHAR(255) NOT NULL DEFAULT '',
        KEY (at_ms)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function sms_settings(): array
{
    $st = pdo()->prepare('SELECT data FROM docs WHERE col = ? AND id = ? AND deleted = 0');
    $st->execute(['app_settings', 'sms']);
    $raw = $st->fetchColumn();
    $s = $raw ? json_decode((string) $raw, true) : null;
    return array_merge(SMS_DEFAULTS, is_array($s) ? array_intersect_key($s, SMS_DEFAULTS) : []);
}

/* Bangladesh mobile numbers only, as 8801XXXXXXXXX */
function sms_phone(string $p): string
{
    $d = preg_replace('/\D/', '', $p);
    if (preg_match('/^01[3-9]\d{8}$/', $d)) return '88' . $d;
    if (preg_match('/^1[3-9]\d{8}$/', $d)) return '880' . $d;
    if (preg_match('/^8801[3-9]\d{8}$/', $d)) return $d;
    return '';
}

function sms_http(string $url, ?array $post): array
{
    if (!function_exists('curl_init')) return [0, '', 'PHP curl is not available on this server'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = curl_exec($ch);
    $err = $body === false ? curl_error($ch) : '';
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $body === false ? '' : (string) $body, $err];
}

/* Alpha answers {"error":0,"msg":"...","data":{...}} - error 0 means success */
function sms_answer(array $r): array
{
    [$code, $body, $err] = $r;
    if ($err !== '') return [false, 'Network: ' . $err, null];
    $j = json_decode($body, true);
    if (!is_array($j)) return [false, 'HTTP ' . $code . ': ' . substr(trim(strip_tags($body)), 0, 150), null];
    $ok = isset($j['error']) && (int) $j['error'] === 0;
    $msg = (string) ($j['msg'] ?? ($ok ? 'OK' : 'Error'));
    if (!$ok && isset($j['error'])) $msg = 'Error ' . $j['error'] . ': ' . $msg;
    return [$ok, substr($msg, 0, 250), $j['data'] ?? null];
}

try {
    $u = current_user();
    if (!$u) fail('unauthenticated', 'Please log in again', 401);
    $acc = $u['account'];
    if (!in_array($acc, ['shop', 'employee'], true)) fail('permission-denied', 'Not allowed', 403);
    sms_tables();

    if ($action === 'status') {
        out(['configured' => sms_key() !== '', 'masking' => sms_sender() !== '', 'settings' => sms_settings(), 'canEdit' => $acc === 'shop']);
    }

    if ($action === 'settings') {
        if ($acc !== 'shop') fail('permission-denied', 'Only the Shop login can change SMS settings', 403);
        $in = (array) ($req->settings ?? []);
        $s = sms_settings();
        foreach (['due', 'sale', 'receive'] as $k) if (array_key_exists($k, $in)) $s[$k] = (bool) $in[$k];
        if (isset($in['lang'])) $s['lang'] = $in['lang'] === 'bn' ? 'bn' : 'en';
        $db = pdo();
        $db->beginTransaction();
        $db->exec("UPDATE counters SET v = v + 1 WHERE k = 'rev'");
        $rev = (int) $db->query("SELECT v FROM counters WHERE k = 'rev'")->fetchColumn();
        $db->prepare('INSERT INTO docs (col, id, rev, deleted, data, updated_ms) VALUES (?, ?, ?, 0, ?, ?)
            ON DUPLICATE KEY UPDATE rev = VALUES(rev), deleted = 0, data = VALUES(data), updated_ms = VALUES(updated_ms)')
            ->execute(['app_settings', 'sms', $rev, json_encode($s, JSON_UNESCAPED_UNICODE), now_ms()]);
        $db->commit();
        out(['settings' => $s]);
    }

    if ($action === 'balance') {
        if ($acc !== 'shop') fail('permission-denied', 'Not allowed', 403);
        if (sms_key() === '') fail('failed-precondition', 'SMS_API_KEY is not set in api/config.php', 400);
        [$ok, $msg, $data] = sms_answer(sms_http(sms_url('balance') . '?' . http_build_query(['api_key' => sms_key()]), null));
        if (!$ok) fail('unavailable', $msg, 502);
        out(['balance' => is_array($data) && isset($data['balance']) ? (string) $data['balance'] : null]);
    }

    if ($action === 'log') {
        if ($acc !== 'shop') fail('permission-denied', 'Not allowed', 403);
        $rows = pdo()->query('SELECT at_ms, account, kind, phone, name, msg, ok, result FROM sms_log ORDER BY id DESC LIMIT 100')->fetchAll();
        out(['log' => $rows]);
    }

    if ($action === 'send') {
        if (sms_key() === '') fail('failed-precondition', 'SMS_API_KEY is not set in api/config.php', 400);
        $kind = (string) ($req->kind ?? '');
        if (!in_array($kind, SMS_KINDS, true)) fail('invalid-argument', 'Unknown SMS kind', 400);
        if ($kind === 'test' && $acc !== 'shop') fail('permission-denied', 'Not allowed', 403);
        $s = sms_settings();
        if (in_array($kind, ['due', 'sale', 'receive'], true) && !$s[$kind]) out(['sent' => false, 'skipped' => 'off']);
        $phone = sms_phone((string) ($req->to ?? ''));
        if ($phone === '') fail('invalid-argument', 'Not a Bangladesh mobile number', 400);
        $msg = trim((string) ($req->msg ?? ''));
        if ($msg === '' || mb_strlen($msg) > 600) fail('invalid-argument', 'The message must be 1 to 600 characters', 400);
        $name = mb_substr(trim((string) ($req->name ?? '')), 0, 190);

        $db = pdo();
        $c = $db->prepare('SELECT COUNT(*) FROM sms_log WHERE ok = 1 AND at_ms > ?');
        $c->execute([now_ms() - 86400000]);
        if ((int) $c->fetchColumn() >= sms_limit()) fail('resource-exhausted', 'Daily SMS limit reached (' . sms_limit() . ')', 429);
        // the same text to the same number within 2 minutes is a double tap: send it once
        $d = $db->prepare('SELECT COUNT(*) FROM sms_log WHERE ok = 1 AND phone = ? AND msg = ? AND at_ms > ?');
        $d->execute([$phone, $msg, now_ms() - 120000]);
        if ((int) $d->fetchColumn() > 0) out(['sent' => true, 'duplicate' => true]);

        $post = ['api_key' => sms_key(), 'msg' => $msg, 'to' => $phone];
        if (sms_sender() !== '') $post['sender_id'] = sms_sender();
        [$ok, $res] = sms_answer(sms_http(sms_url('send'), $post));
        $db->prepare('INSERT INTO sms_log (at_ms, account, kind, phone, name, msg, ok, result) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([now_ms(), $acc, $kind, $phone, $name, $msg, $ok ? 1 : 0, $res]);
        if (!$ok) fail('unavailable', $res, 502);
        out(['sent' => true]);
    }

    fail('invalid-argument', 'Unknown action', 400);
} catch (PDOException $e) {
    if (pdo()->inTransaction()) pdo()->rollBack();
    fail('internal', 'Database error', 500);
}
