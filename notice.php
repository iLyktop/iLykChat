<?php
declare(strict_types=1);

/**
 * notice.php — 公告弹窗（用户端 API，兼容 SQLite 与 MySQL）
 */
require __DIR__ . '/config.php';
send_cors();
ensure_schema();

$uid = current_uid();
if (!$uid) err_out('未登录', 401);

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

switch ($action) {
    case 'list':    api_ann_list($uid);    break;
    case 'view':    api_ann_view($uid);    break;
    case 'dismiss': api_ann_dismiss($uid); break;
    default:        err_out('未知操作', 400);
}

function api_ann_list(int $uid): void {
    $now = time();
    $st = db()->prepare("
        SELECT a.id, a.title, a.content, a.type,
               a.allow_dismiss, a.show_mode, a.show_count,
               a.start_at, a.end_at, a.created_at, a.sort_order,
               COALESCE(v.view_count, 0) AS my_view_count
        FROM announcements a
        LEFT JOIN announcement_views v ON v.ann_id = a.id AND v.user_id = ?
        WHERE a.status = 'active'
          AND (a.start_at = 0 OR a.start_at <= ?)
          AND (a.end_at = 0 OR a.end_at > ?)
          AND COALESCE(v.dismissed, 0) = 0
          AND (
              a.show_mode = 'always'
              OR COALESCE(v.view_count, 0) < a.show_count
          )
        ORDER BY a.sort_order DESC, a.id DESC
    ");
    $st->execute([$uid, $now, $now]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['id']            = (int)$r['id'];
        $r['allow_dismiss'] = (int)$r['allow_dismiss'];
        $r['show_count']    = (int)$r['show_count'];
        $r['start_at']      = (int)$r['start_at'];
        $r['end_at']        = (int)$r['end_at'];
        $r['created_at']    = (int)$r['created_at'];
        $r['sort_order']    = (int)$r['sort_order'];
        $r['my_view_count'] = (int)$r['my_view_count'];
    }
    unset($r);
    json_out($rows);
}

function api_ann_view(int $uid): void {
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    if ($id <= 0) err_out('参数错误');
    db_upsert(
        'announcement_views',
        ['ann_id' => $id, 'user_id' => $uid, 'view_count' => 1, 'last_view_at' => time()],
        ['ann_id', 'user_id'],
        ['view_count' => ['expr' => 'view_count + 1'], 'last_view_at']
    );
    json_out(['ok' => true]);
}

function api_ann_dismiss(int $uid): void {
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    if ($id <= 0) err_out('参数错误');
    $st = db()->prepare('SELECT allow_dismiss FROM announcements WHERE id=? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) err_out('公告不存在', 404);
    if (empty($row['allow_dismiss'])) err_out('该公告不允许「不再提示」');
    db_upsert(
        'announcement_views',
        ['ann_id' => $id, 'user_id' => $uid, 'view_count' => 0, 'dismissed' => 1, 'dismissed_at' => time()],
        ['ann_id', 'user_id'],
        ['dismissed' => 1, 'dismissed_at']
    );
    json_out(['ok' => true]);
}
