<?php
/* One-time setup and password reset page.
   Open https://your-domain/setup.php, type the SETUP_KEY from api/config.php,
   and set the passwords. Running it again is safe: it only creates what is missing,
   and a password box left empty keeps that login's current password. */
declare(strict_types=1);
require __DIR__ . '/api/lib.php';
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
$keyOk = defined('SETUP_KEY') && strlen(SETUP_KEY) >= 16 && SETUP_KEY !== 'change-me-to-a-long-random-secret';
$msgs = []; $errs = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$keyOk) {
        $errs[] = 'Set a SETUP_KEY of at least 16 characters in api/config.php first.';
    } elseif (!hash_equals(SETUP_KEY, (string) ($_POST['key'] ?? ''))) {
        usleep(800000);
        $errs[] = 'The setup key is not right.';
    } else {
        try {
            $db = pdo();
            $sql = file_get_contents(__DIR__ . '/api/schema.sql');
            $sql = preg_replace('/^\s*--.*$/m', '', (string) $sql);
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) $db->exec($stmt);
            $msgs[] = 'Database tables are ready.';
            $ins = $db->prepare('INSERT IGNORE INTO users (account, email) VALUES (?, ?)');
            foreach (ACCOUNTS as $acc => $a) $ins->execute([$acc, $a['email']]);
            foreach (ACCOUNTS as $acc => $a) {
                $pw = (string) ($_POST['pw_' . $acc] ?? '');
                if ($pw === '') continue;
                if (strlen($pw) < 6) { $errs[] = $a['label'] . ': the password must have at least 6 characters (not changed).'; continue; }
                $db->prepare('UPDATE users SET password_hash = ?, pw_changed_ms = ? WHERE account = ?')
                   ->execute([password_hash($pw, PASSWORD_DEFAULT), now_ms(), $acc]);
                // a new password signs that login out on every device
                $db->prepare('DELETE s FROM auth_sessions s JOIN users u ON u.id = s.user_id WHERE u.account = ?')->execute([$acc]);
                $msgs[] = $a['label'] . ' password is set.';
            }
        } catch (Throwable $e) {
            error_log('setup.php: ' . $e->getMessage());
            $errs[] = 'Database error: ' . $e->getMessage() . ' (check DB_HOST, DB_NAME, DB_USER and DB_PASS in api/config.php)';
        }
    }
}

$status = [];
try {
    foreach (pdo()->query('SELECT account, password_hash <> \'\' AS has_pw FROM users') as $r) $status[$r['account']] = (bool) $r['has_pw'];
} catch (Throwable $e) { /* tables not created yet */ }
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Setup — Mohammadia</title>
<style>
body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;background:#f3f4f6;color:#111827}
.box{max-width:480px;margin:40px auto;background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:26px}
h1{font-size:20px;margin:0 0 6px}p{color:#4b5563;font-size:14px;line-height:1.5}
label{display:block;font-weight:600;font-size:13px;margin:14px 0 5px}
input{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #d1d5db;border-radius:8px;font-size:15px}
small{color:#6b7280;font-weight:400}
button{margin-top:20px;width:100%;padding:12px;border:0;border-radius:8px;background:#1a73e8;color:#fff;font-size:15px;font-weight:600;cursor:pointer}
.ok,.err{padding:10px 12px;border-radius:8px;font-size:14px;margin:8px 0}.ok{background:#e6f4ea;color:#137333}.err{background:#fce8e6;color:#b3261e}
a{color:#1a73e8}
</style></head><body><div class="box">
<h1>Mohammadia — setup</h1>
<p>Creates the database tables and sets the passwords of the logins (Shop, Bank and Sunnah). Leave a password empty to keep it as it is. Setting a password signs that login out on every device.</p>
<?php foreach ($msgs as $m) echo '<div class="ok">' . h($m) . '</div>'; foreach ($errs as $m) echo '<div class="err">' . h($m) . '</div>'; ?>
<?php if (!$keyOk) echo '<div class="err">Put your own SETUP_KEY (16 characters or more) into api/config.php, then reload this page.</div>'; ?>
<form method="post" autocomplete="off">
<label>Setup key <small>(SETUP_KEY in api/config.php)</small></label><input type="password" name="key" required>
<?php foreach (ACCOUNTS as $acc => $a): ?>
<label><?= h($a['label']) ?> password <small><?= isset($status[$acc]) ? ($status[$acc] ? '· set' : '· not set yet') : '' ?></small></label>
<input type="password" name="pw_<?= h($acc) ?>" minlength="6" autocomplete="new-password">
<?php endforeach; ?>
<button type="submit">Save</button>
</form>
<p style="margin-top:18px">Then open <a href="./">the app</a>. To bring the old Firebase data over, open <a href="migrate.html">migrate.html</a>.</p>
</div></body></html>
