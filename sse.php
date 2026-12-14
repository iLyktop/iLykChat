<?php
declare(strict_types=1);

/**
 * sse.php — Server-Sent Events 实时推送长连接（兼容 SQLite WAL + MySQL）
 */
require __DIR__ . '/config.php';

const SSE_MAX_RUN    = 55;
const SSE_TICK_US    = 250000;
const SSE_PING_SEC   = 10;
const SSE_SAFETY_SEC = 10;

$origin = trim(site_setting('cors_origin', '*')) ?: '*';
header('Access-Control-Allow-Origin: ' . $origin);
header('Access-Control-Allow-Headers: Content-Type, Authorization');

$uid = current_uid();
if (!$uid) {
    http_response_code(401);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'unauthorized';
    exit;
}

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-transform');
header('Connection: keep-alive');
header('X-Accel-Buffering: no');

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

@ini_set('zlib.output_compression', '0');
@ini_set('output_buffering', '0');
@ini_set('implicit_flush', '1');
while (ob_get_level() > 0) { @ob_end_flush(); }

set_time_limit(0);
ignore_user_abort(false);

$type = (string)($_GET['type'] ?? 'global');
$cid  = (int)($_GET['id'] ?? 0);

$afterMsg = 0;
$afterEvt = 0;
$lastEventId = (string)($_SERVER['HTTP_LAST_EVENT_ID'] ?? '');
if ($lastEventId !== '' && preg_match('/m(\d+)e(\d+)/', $lastEventId, $mm)) {
    $afterMsg = (int)$mm[1];
    $afterEvt = (int)$mm[2];
} else {
    $afterMsg = (int)($_GET['after'] ?? 0);
    $afterEvt = (int)($_GET['afterEvent'] ?? 0);
}

ensure_schema();

if ($type === 'private' && !are_friends($uid, $cid)) { sse_send('error', ['error' => '无权限']); exit; }
if ($type === 'group'   && !sse_in_group($uid, $cid)) { sse_send('error', ['error' => '无权限']); exit; }

echo "retry: 500\n\n";
@flush();

$haveSig   = app_cache_dir() !== '';
$sig       = sig_read($uid);
$start     = time();
$lastPing  = time();
$lastCheck = 0;
$syncSnap  = $haveSig ? null : sse_sync_snapshot($uid);
db_release();

while (true) {
    if (connection_aborted()) break;
    if (time() - $start >= SSE_MAX_RUN) break;

    $now = time();
    $changed = ['c' => false, 'r' => false, 'g' => false];
    if ($haveSig) {
        $cur = sig_read($uid);
        foreach (['c', 'r', 'g'] as $k) {
            if ($cur[$k] !== $sig[$k]) { $changed[$k] = true; }
        }
        $sig = $cur;
    }
    $due = $lastCheck === 0 || ($now - $lastCheck) >= ($haveSig ? SSE_SAFETY_SEC : 2);

    if (($type === 'private' || $type === 'group') && ($changed['c'] || $due)) {
        try {
            [$msgs, $events, $afterMsg, $afterEvt] = sse_fetch_conv($type, $cid, $uid, $afterMsg, $afterEvt);
            $cursor = "m{$afterMsg}e{$afterEvt}";
            foreach ($msgs as $msg)  sse_send('message_new', $msg, $cursor);
            foreach ($events as $ev) sse_send('msg_event',  $ev,  $cursor);
        } catch (Throwable $e) {
            error_log('[sse] fetch_conv: ' . $e->getMessage());
        }
        $lastCheck = $now;
        db_release();
    } elseif ($due) {
        $lastCheck = $now;
    }

    if ($haveSig) {
        if ($changed['c'] || $changed['r'] || $changed['g']) {
            sse_send('sync', ['t' => $now, 'chats' => $changed['c'], 'reqs' => $changed['r'], 'ginv' => $changed['g']]);
        }
    } elseif ($due) {
        try {
            $snap = sse_sync_snapshot($uid);
            if ($syncSnap !== null && $snap !== $syncSnap) sse_send('sync', ['t' => $now]);
            $syncSnap = $snap;
        } catch (Throwable $e) {
            error_log('[sse] sync_snapshot: ' . $e->getMessage());
        }
        db_release();
    }

    if ($now - $lastPing >= SSE_PING_SEC) {
        echo ": ping\n\n";
        @flush();
        $lastPing = $now;
    }

    usleep(SSE_TICK_US);
}
exit;

function sse_send(string $event, $data, ?string $id = null): void {
    if ($id !== null) echo "id: $id\n";
    echo "event: $event\n";
    echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
    @flush();
}

function sse_in_group(int $uid, int $gid): bool {
    $m = group_member($gid, $uid);
    return $m !== null && $m['status'] === 'active';
}

function sse_fetch_conv(string $type, int $cid, int $uid, int $afterMsg, int $afterEvt): array {
    $pdo = db();
    if ($type === 'private') {
        $cols = 'id,sender_id,receiver_id,content,quote,edited_content,status,created_at';
        $st = $pdo->prepare(
            "SELECT * FROM (
                SELECT $cols FROM messages WHERE sender_id=? AND receiver_id=? AND id>?
                UNION ALL
                SELECT $cols FROM messages WHERE sender_id=? AND receiver_id=? AND id>?
             ) t ORDER BY id ASC"
        );
        $st->execute([$uid, $cid, $afterMsg, $cid, $uid, $afterMsg]);
        $msgs = $st->fetchAll();

        $ev = $pdo->prepare(
            "SELECT e.id,e.msg_id,e.event_type,e.new_content FROM msg_events e
             JOIN messages m ON m.id=e.msg_id
             WHERE e.table_name='messages' AND e.id>?
               AND ((m.sender_id=? AND m.receiver_id=?) OR (m.sender_id=? AND m.receiver_id=?))
             ORDER BY e.id ASC"
        );
        $ev->execute([$afterEvt, $uid, $cid, $cid, $uid]);
        $events = $ev->fetchAll();
    } else {
        $st = $pdo->prepare(
            "SELECT m.id,m.group_id,m.sender_id,m.content,m.quote,m.edited_content,m.status,m.created_at,u.username AS sender_name
             FROM group_messages m JOIN users u ON u.id=m.sender_id
             WHERE m.group_id=? AND m.id>? ORDER BY m.id ASC"
        );
        $st->execute([$cid, $afterMsg]);
        $msgs = $st->fetchAll();

        $ev = $pdo->prepare(
            "SELECT e.id,e.msg_id,e.event_type,e.new_content FROM msg_events e
             JOIN group_messages m ON m.id=e.msg_id
             WHERE e.table_name='group_messages' AND e.id>? AND m.group_id=? ORDER BY e.id ASC"
        );
        $ev->execute([$afterEvt, $cid]);
        $events = $ev->fetchAll();
    }

    foreach ($msgs as $m)   { if ((int)$m['id'] > $afterMsg) $afterMsg = (int)$m['id']; }
    foreach ($events as $e) { if ((int)$e['id'] > $afterEvt) $afterEvt = (int)$e['id']; }
    return [$msgs, $events, $afterMsg, $afterEvt];
}

function sse_sync_snapshot(int $uid): string {
    $pdo = db();
    $a = $pdo->prepare('SELECT COALESCE(MAX(id),0) FROM messages WHERE receiver_id=? OR sender_id=?');
    $a->execute([$uid, $uid]); $maxPriv = (int)$a->fetchColumn();

    $b = $pdo->prepare(
        "SELECT COALESCE(MAX(m.id),0) FROM group_messages m
         JOIN group_members gm ON gm.group_id=m.group_id
         WHERE gm.user_id=? AND gm.status='active'"
    );
    $b->execute([$uid]); $maxGrp = (int)$b->fetchColumn();

    $c = $pdo->prepare("SELECT COUNT(*) FROM friendships WHERE addressee_id=? AND status='pending'");
    $c->execute([$uid]); $reqs = (int)$c->fetchColumn();

    $d = $pdo->prepare("SELECT COUNT(*) FROM group_members WHERE user_id=? AND status='invited'");
    $d->execute([$uid]); $inv = (int)$d->fetchColumn();

    $e = $pdo->prepare('SELECT COALESCE(MAX(id),0) FROM friendships WHERE requester_id=? OR addressee_id=?');
    $e->execute([$uid, $uid]); $fr = (int)$e->fetchColumn();

    return "$maxPriv:$maxGrp:$reqs:$inv:$fr";
}
