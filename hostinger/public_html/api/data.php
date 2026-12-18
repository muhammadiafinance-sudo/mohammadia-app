<?php
/* The document store behind js/fbm.js.
   Every document is one row: (col, id) -> JSON data, with a revision number.
   One counter gives every write a new, higher revision, so a device can ask
   "what changed since revision N?" (that is how live updates work).
   A deleted document keeps a row with deleted = 1 so other devices learn about it. */
declare(strict_types=1);
require __DIR__ . '/lib.php';

$req = read_request();
$op = (string) ($req->op ?? '');

if ($op === 'import') { do_import($req); }

$user = current_user();
if (!$user) fail('unauthenticated', 'Please log in again', 401);
$account = $user['account'];

try {
    switch ($op) {
        case 'get':    out(op_get($account, (string) ($req->p ?? ''))); break;
        case 'query':  out(op_query($account, (string) ($req->p ?? ''), $req->wh ?? [])); break;
        case 'watch':  out(op_watch($account, $req->w ?? [])); break;
        case 'commit': out(op_commit($account, $req->writes ?? [], $req->reads ?? null)); break;
    }
    fail('invalid-argument', 'Unknown op', 400);
} catch (PDOException $e) {
    error_log('data.php: ' . $e->getMessage());
    fail('internal', 'Database error', 500);
}

/* ------------------------------------------------------------------ */

function dec_json(?string $s)
{
    if ($s === null) return null;
    return json_decode($s);
}
function enc_json($v): string
{
    $s = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    if ($s === false) fail('invalid-argument', 'Data cannot be saved', 400);
    return $s;
}

function read_cursor(PDO $db): int
{
    return (int) $db->query("SELECT v FROM counters WHERE k = 'rev'")->fetchColumn();
}

function op_get(string $account, string $path): array
{
    [$col, $id] = split_doc($path);
    if (!allowed($account, $col, $id, 'read')) fail('permission-denied', 'Missing or insufficient permissions.', 403);
    $db = pdo();
    $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    $cur = read_cursor($db);
    $st = $db->prepare('SELECT rev, deleted, data FROM docs WHERE col = ? AND id = ?');
    $st->execute([$col, $id]);
    $r = $st->fetch();
    $db->exec('COMMIT');
    return ['cur' => $cur, 'doc' => $r ? ['r' => (int) $r['rev'], 'd' => $r['deleted'] ? null : dec_json($r['data'])] : null];
}

/* where() filter, done here in PHP (the lists are small enough) */
function field_of($data, string $fp)
{
    $o = $data;
    foreach (explode('.', $fp) as $k) {
        if (!is_object($o) || !property_exists($o, $k)) return [false, null];
        $o = $o->$k;
    }
    return [true, $o];
}
function norm($v)
{
    if (is_object($v) && isset($v->__ts) && count(get_object_vars($v)) === 1) return (float) $v->__ts;
    return $v;
}
function cmp_vals($a, $b): ?int
{
    $a = norm($a); $b = norm($b);
    if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) return $a <=> $b;
    if (is_string($a) && is_string($b)) return strcmp($a, $b) <=> 0;
    if (is_bool($a) && is_bool($b)) return $a <=> $b;
    if ($a === null && $b === null) return 0;
    return null;
}
function matches_where($data, array $wh): bool
{
    foreach ($wh as $w) {
        if (!is_array($w) || count($w) < 3) continue;
        [$ok, $v] = field_of($data, (string) $w[0]);
        if (!$ok) return false;
        $op = (string) $w[1]; $x = $w[2];
        if ($op === 'in') { $hit = false; foreach ((array) $x as $y) if (cmp_vals($v, $y) === 0) $hit = true; if (!$hit) return false; continue; }
        if ($op === 'array-contains') { $hit = false; if (is_array($v)) foreach ($v as $y) if (cmp_vals($y, $x) === 0) $hit = true; if (!$hit) return false; continue; }
        $c = cmp_vals($v, $x);
        if ($op === '==' && $c !== 0) return false;
        if ($op === '!=' && $c === 0) return false;
        if ($op === '>' && !($c !== null && $c > 0)) return false;
        if ($op === '>=' && !($c !== null && $c >= 0)) return false;
        if ($op === '<' && !($c !== null && $c < 0)) return false;
        if ($op === '<=' && !($c !== null && $c <= 0)) return false;
    }
    return true;
}

function op_query(string $account, string $col, $wh): array
{
    check_col($col);
    if (!allowed($account, $col, '*', 'read')) fail('permission-denied', 'Missing or insufficient permissions.', 403);
    $wh = is_array($wh) ? $wh : [];
    $db = pdo();
    $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    $cur = read_cursor($db);
    $st = $db->prepare('SELECT id, rev, data FROM docs WHERE col = ? AND deleted = 0');
    $st->execute([$col]);
    $docs = [];
    while ($r = $st->fetch()) {
        $d = dec_json($r['data']);
        if ($wh && !matches_where($d, $wh)) continue;
        $docs[] = ['id' => $r['id'], 'r' => (int) $r['rev'], 'd' => $d];
    }
    $db->exec('COMMIT');
    return ['cur' => $cur, 'docs' => $docs];
}

function op_watch(string $account, $w): array
{
    if (!is_array($w) || count($w) > 50) fail('invalid-argument', 'Bad watch list', 400);
    $db = pdo();
    $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
    $cur = read_cursor($db);
    $qc = $db->prepare('SELECT id, rev, deleted, data FROM docs WHERE col = ? AND rev > ? ORDER BY rev');
    $qd = $db->prepare('SELECT id, rev, deleted, data FROM docs WHERE col = ? AND id = ? AND rev > ?');
    $res = [];
    foreach ($w as $x) {
        if (!is_object($x)) fail('invalid-argument', 'Bad watch entry', 400);
        $since = (int) ($x->s ?? 0);
        $p = (string) ($x->p ?? '');
        $ch = [];
        if (($x->t ?? '') === 'c') {
            check_col($p);
            if (!allowed($account, $p, '*', 'read')) fail('permission-denied', 'Missing or insufficient permissions.', 403);
            if ($since < $cur) {
                $qc->execute([$p, $since]);
                while ($r = $qc->fetch()) $ch[] = ['id' => $r['id'], 'r' => (int) $r['rev'], 'd' => $r['deleted'] ? null : dec_json($r['data'])];
            }
        } else {
            [$col, $id] = split_doc($p);
            if (!allowed($account, $col, $id, 'read')) fail('permission-denied', 'Missing or insufficient permissions.', 403);
            if ($since < $cur) {
                $qd->execute([$col, $id, $since]);
                if ($r = $qd->fetch()) $ch[] = ['id' => $r['id'], 'r' => (int) $r['rev'], 'd' => $r['deleted'] ? null : dec_json($r['data'])];
            }
        }
        $res[] = ['cur' => $cur, 'ch' => $ch];
    }
    $db->exec('COMMIT');
    return ['res' => $res];
}

/* ---------- applying a write to a document (the same rules as Firestore) ---------- */
function is_map($v): bool { return is_object($v) && !(isset($v->__ts) && count(get_object_vars($v)) === 1); }
function fv($v): ?string { return (is_object($v) && isset($v->__fv) && count(get_object_vars($v)) === 1) ? (string) $v->__fv : null; }
function resolve_fv($v, int $now)
{
    if (is_array($v)) { foreach ($v as $i => $x) $v[$i] = resolve_fv($x, $now); return $v; }
    if (!is_object($v)) return $v;
    $k = fv($v);
    if ($k === 'serverTimestamp') return (object) ['__ts' => $now];
    $o = new stdClass();
    foreach (get_object_vars($v) as $key => $x) {
        if (fv($x) === 'delete') continue;
        $o->$key = resolve_fv($x, $now);
    }
    return $o;
}
function merge_into(object $base, object $patch, int $now): object
{
    foreach (get_object_vars($patch) as $k => $p) {
        $kind = fv($p);
        if ($kind === 'delete') { unset($base->$k); continue; }
        if ($kind === 'serverTimestamp') { $base->$k = (object) ['__ts' => $now]; continue; }
        if (is_map($p)) {
            if (!isset($base->$k) || !is_map($base->$k)) $base->$k = new stdClass();
            merge_into($base->$k, $p, $now);
        } else {
            $base->$k = resolve_fv($p, $now);
        }
    }
    return $base;
}
function apply_update(object $base, object $fields, int $now): object
{
    foreach (get_object_vars($fields) as $fp => $v) {
        $parts = explode('.', (string) $fp);
        $o = $base;
        for ($i = 0; $i < count($parts) - 1; $i++) {
            $k = $parts[$i];
            if (!isset($o->$k) || !is_map($o->$k)) $o->$k = new stdClass();
            $o = $o->$k;
        }
        $last = $parts[count($parts) - 1];
        if (fv($v) === 'delete') unset($o->$last);
        else $o->$last = resolve_fv($v, $now);
    }
    return $base;
}

function op_commit(string $account, $writes, $reads): array
{
    if (!is_array($writes) || !$writes || count($writes) > 500) fail('invalid-argument', 'Bad write list', 400);
    $db = pdo();
    $now = now_ms();
    // check everything first, so nothing is written when one part is not allowed
    $plan = [];
    foreach ($writes as $w) {
        if (!is_object($w)) fail('invalid-argument', 'Bad write', 400);
        $o = (string) ($w->o ?? '');
        [$col, $id] = split_doc((string) ($w->p ?? ''));
        if (!in_array($o, ['set', 'update', 'delete'], true)) fail('invalid-argument', 'Bad write type', 400);
        if (!allowed($account, $col, $id, $o === 'delete' ? 'delete' : 'write')) fail('permission-denied', 'Missing or insufficient permissions.', 403);
        if ($o !== 'delete' && !is_object($w->d ?? null)) fail('invalid-argument', 'Document data must be an object', 400);
        $plan[] = [$o, $col, $id, $w->d ?? null, !empty($w->m)];
    }
    $db->beginTransaction();
    try {
        // one writer at a time: this row lock also keeps revisions in commit order
        $db->exec("UPDATE counters SET v = v + 1 WHERE k = 'rev'");
        $rev = (int) $db->query("SELECT v FROM counters WHERE k = 'rev'")->fetchColumn();

        $sel = $db->prepare('SELECT rev, deleted, data FROM docs WHERE col = ? AND id = ? FOR UPDATE');
        if (is_array($reads)) {          // a transaction: what it read must not have changed since
            foreach ($reads as $r) {
                [$col, $id] = split_doc((string) ($r->p ?? ''));
                $sel->execute([$col, $id]);
                $row = $sel->fetch();
                $have = $row ? (int) $row['rev'] : 0;
                if ($have !== (int) ($r->r ?? -1)) { $db->rollBack(); fail('aborted', 'The data changed, please try again', 409); }
            }
        }
        $up = $db->prepare('INSERT INTO docs (col, id, rev, deleted, data, updated_ms) VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE rev = VALUES(rev), deleted = VALUES(deleted), data = VALUES(data), updated_ms = VALUES(updated_ms)');
        $res = [];
        foreach ($plan as [$o, $col, $id, $d, $merge]) {
            $sel->execute([$col, $id]);
            $row = $sel->fetch();
            $exists = $row && !$row['deleted'];
            if ($o === 'delete') {
                if ($row) $up->execute([$col, $id, $rev, 1, null, $now]);
                $res[] = ['p' => $col . '/' . $id, 'r' => $rev, 'd' => null];
                continue;
            }
            if ($o === 'update') {
                if (!$exists) { $db->rollBack(); fail('not-found', 'No document to update: ' . $col . '/' . $id, 404); }
                $new = apply_update(dec_json($row['data']) ?: new stdClass(), $d, $now);
            } elseif ($merge) {
                $base = $exists ? (dec_json($row['data']) ?: new stdClass()) : new stdClass();
                $new = merge_into($base, $d, $now);
            } else {
                $new = resolve_fv($d, $now);
            }
            $json = enc_json($new);
            if (strlen($json) > 15 * 1024 * 1024) { $db->rollBack(); fail('invalid-argument', 'Document is too large', 400); }
            $up->execute([$col, $id, $rev, 0, $json, $now]);
            $res[] = ['p' => $col . '/' . $id, 'r' => $rev, 'd' => $new];
        }
        $db->commit();
        return ['res' => $res, 'rev' => $rev];
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/* ---------- import (used once by migrate.html to copy the Firebase data in) ---------- */
function do_import(object $req): void
{
    $key = (string) ($_SERVER['HTTP_X_SETUP_KEY'] ?? '');
    if (!defined('SETUP_KEY') || strlen(SETUP_KEY) < 16 || SETUP_KEY === 'change-me-to-a-long-random-secret' || !hash_equals(SETUP_KEY, $key)) {
        fail('permission-denied', 'Wrong setup key', 403);
    }
    $docs = $req->docs ?? [];
    if (!is_array($docs) || count($docs) > 1000) fail('invalid-argument', 'Bad import list', 400);
    $db = pdo();
    $db->beginTransaction();
    $db->exec("UPDATE counters SET v = v + 1 WHERE k = 'rev'");
    $rev = (int) $db->query("SELECT v FROM counters WHERE k = 'rev'")->fetchColumn();
    $up = $db->prepare('INSERT INTO docs (col, id, rev, deleted, data, updated_ms) VALUES (?, ?, ?, 0, ?, ?)
        ON DUPLICATE KEY UPDATE rev = VALUES(rev), deleted = 0, data = VALUES(data), updated_ms = VALUES(updated_ms)');
    $n = 0;
    foreach ($docs as $x) {
        [$col, $id] = split_doc((string) ($x->p ?? ''));
        if (!is_object($x->d ?? null)) continue;
        $up->execute([$col, $id, $rev, enc_json($x->d), now_ms()]);
        $n++;
    }
    $db->commit();
    out(['ok' => true, 'imported' => $n]);
}
