<?php
/* Login, logout, "who am I" and change password. */
declare(strict_types=1);
require __DIR__ . '/lib.php';

$req = read_request();
$action = (string) ($req->action ?? '');

try {
    if ($action === 'me') {
        $u = current_user();
        out(['user' => $u ? public_user($u) : null]);
    }

    if ($action === 'login') {
        $email = strtolower(trim((string) ($req->email ?? '')));
        $password = (string) ($req->password ?? '');
        $db = pdo();
        $ip = client_ip();
        // at most 8 wrong passwords per 15 minutes from one address
        $db->prepare('DELETE FROM login_failures WHERE at < ?')->execute([time() - 86400]);
        $c = $db->prepare('SELECT COUNT(*) FROM login_failures WHERE ip = ? AND at > ?');
        $c->execute([$ip, time() - 900]);
        if ((int) $c->fetchColumn() >= 8) fail('auth/too-many-requests', 'Too many wrong attempts', 429);

        $st = $db->prepare('SELECT * FROM users WHERE email = ?');
        $st->execute([$email]);
        $u = $st->fetch();
        if (!$u || !isset(ACCOUNTS[$u['account']]) || !$u['password_hash'] || !password_verify($password, $u['password_hash'])) {
            $db->prepare('INSERT INTO login_failures (ip, at) VALUES (?, ?)')->execute([$ip, time()]);
            usleep(400000);
            fail('auth/invalid-credential', 'Incorrect password', 401);
        }
        if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
            $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
        }
        $tok = bin2hex(random_bytes(32));
        $exp = time() + SESSION_DAYS * 86400;
        $db->prepare('INSERT INTO auth_sessions (token_hash, user_id, created_at, last_seen, expires_at, ip, agent) VALUES (?, ?, ?, ?, ?, ?, ?)')
           ->execute([hash('sha256', $tok), $u['id'], time(), time(), $exp, $ip, substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250)]);
        $db->prepare('DELETE FROM auth_sessions WHERE expires_at < ?')->execute([time()]);
        set_session_cookie($tok, $exp);
        out(['user' => public_user($u)]);
    }

    if ($action === 'logout') {
        $tok = $_COOKIE[SESSION_COOKIE] ?? '';
        if (is_string($tok) && $tok !== '') pdo()->prepare('DELETE FROM auth_sessions WHERE token_hash = ?')->execute([hash('sha256', $tok)]);
        set_session_cookie('', time() - 3600);
        out(['ok' => true]);
    }

    if ($action === 'password') {
        $u = current_user();
        if (!$u) fail('unauthenticated', 'Please log in again', 401);
        $cur = (string) ($req->current ?? '');
        $next = (string) ($req->next ?? '');
        $st = pdo()->prepare('SELECT password_hash FROM users WHERE id = ?');
        $st->execute([$u['id']]);
        if (!password_verify($cur, (string) $st->fetchColumn())) fail('auth/wrong-password', 'The current password is not right', 400);
        if (strlen($next) < 6) fail('auth/weak-password', 'The new password must have at least 6 characters', 400);
        $ms = now_ms();
        pdo()->prepare('UPDATE users SET password_hash = ?, pw_changed_ms = ? WHERE id = ?')->execute([password_hash($next, PASSWORD_DEFAULT), $ms, $u['id']]);
        // every other device of this login is signed out (like a Firebase password reset)
        pdo()->prepare('DELETE FROM auth_sessions WHERE user_id = ? AND id <> ?')->execute([$u['id'], $u['sid']]);
        out(['ok' => true, 'pwAt' => $ms]);
    }

    fail('invalid-argument', 'Unknown action', 400);
} catch (PDOException $e) {
    error_log('auth.php: ' . $e->getMessage());
    fail('internal', 'Database error', 500);
}
