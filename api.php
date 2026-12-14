<?php
declare(strict_types=1);

/**
 * api.php — 统一路由分发 + 业务逻辑
 * 调用约定：api.php?route=/api/xxx&其他query参数...
 */
require __DIR__ . '/config.php';
send_cors();

$route  = (string)($_GET['route'] ?? '/');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// 图片代理不访问数据库，跳过 schema 迁移检查，直接加速响应
if ($route === '/api/proxy/image' && $method === 'GET') {
    try {
        api_proxy_image();
    } catch (Throwable $e) {
        error_log('[api] proxy_image: ' . $e->getMessage());
        err_out('代理请求失败', 502);
    }
    exit;
}

ensure_schema();   // 一次性迁移：取代原来每个请求都执行的 CREATE TABLE / ALTER TABLE / SHOW COLUMNS

try {
    dispatch($route, $method);
} catch (Throwable $e) {
    error_log('[api] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    if (db_is_duplicate_error($e)) err_out('数据已存在，请勿重复提交', 409);
    err_out(app_debug() ? '服务器内部错误: ' . $e->getMessage() : '服务器内部错误', 500);
}

// ──────────────── 路由分发 ────────────────
function dispatch(string $p, string $m): void {
    // —— 免登录 ——
    if ($p === '/api/site/config' && $m === 'GET')   { json_out(site_public_config()); return; }
    if ($p === '/api/site/doc'    && $m === 'GET')   {
        $type = (string)($_GET['type'] ?? '');
        if (!in_array($type, ['about', 'tos'], true)) err_out('文档不存在', 404);
        header('Content-Type: text/markdown; charset=utf-8');
        header('Cache-Control: no-store');
        echo site_get_doc($type);
        exit;
    }
    if ($p === '/api/proxy/image' && $m === 'GET')   { api_proxy_image(); return; }
    if ($p === '/api/auth/register' && $m === 'POST'){ api_register();    return; }
    if ($p === '/api/auth/login'    && $m === 'POST'){ api_login();       return; }
    if ($p === '/api/auth/logout'   && $m === 'POST'){ json_out(['ok' => true]); return; } // JWT 无状态，客户端丢弃即可

    // —— 鉴权 ——
    $uid = current_uid();
    if (!$uid) err_out('未登录', 401);

    if ($p === '/api/me' && $m === 'GET') { api_get_me($uid); return; }
    if ($p === '/api/me' && $m === 'PUT') { api_put_me($uid); return; }
    if ($p === '/api/me/password' && $m === 'PUT') { api_put_password($uid); return; }

    if ($p === '/api/users/search' && $m === 'GET') { api_search_user($uid); return; }
    if (preg_match('#^/api/users/(\d+)$#', $p, $t) && $m === 'GET') { api_get_user($uid, (int)$t[1]); return; }

    if ($p === '/api/friends' && $m === 'GET') { api_get_friends($uid); return; }
    if ($p === '/api/friends/requests' && $m === 'GET') { api_get_friend_reqs($uid); return; }
    if ($p === '/api/friends/request' && $m === 'POST') { api_send_friend_req($uid); return; }
    if (preg_match('#^/api/friends/requests/(\d+)$#', $p, $t) && $m === 'PUT') { api_respond_friend($uid, (int)$t[1]); return; }
    // —— 拉黑好友 ——
    if ($p === '/api/friends/blocked' && $m === 'GET') { api_get_blocked($uid); return; }
    if ($p === '/api/friends/block' && $m === 'POST') { api_block_friend($uid); return; }
    if (preg_match('#^/api/friends/block/(\d+)$#', $p, $t) && $m === 'DELETE') { api_unblock_friend($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/friends/(\d+)/remark$#', $p, $t) && $m === 'POST') { api_set_remark($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/friends/(\d+)$#', $p, $t) && $m === 'DELETE') { api_delete_friend($uid, (int)$t[1]); return; }

    if ($p === '/api/chats' && $m === 'GET') { api_get_chats($uid); return; }
    if ($p === '/api/chats/flag' && $m === 'POST') { api_toggle_chat_flag($uid); return; }

    // 私聊：撤回/编辑须先于 get/send 匹配
    if (preg_match('#^/api/messages/(\d+)/(\d+)$#', $p, $t) && $m === 'DELETE') { api_recall_msg($uid, (int)$t[1], (int)$t[2]); return; }
    if (preg_match('#^/api/messages/(\d+)/(\d+)$#', $p, $t) && $m === 'PUT')    { api_edit_msg($uid, (int)$t[1], (int)$t[2]); return; }
    if (preg_match('#^/api/messages/(\d+)/poll$#', $p, $t)  && $m === 'GET')    { api_poll_msgs($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/messages/(\d+)$#', $p, $t)       && $m === 'GET')    { api_get_msgs($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/messages/(\d+)$#', $p, $t)       && $m === 'POST')   { api_send_msg($uid, (int)$t[1]); return; }

    // 群组与推送
    if ($p === '/api/push/subscribe' && $m === 'POST') { api_push_subscribe($uid); return; }
    if ($p === '/api/push/fcm'       && $m === 'POST') { api_fcm_register($uid); return; }
    if ($p === '/api/push/fcm'       && $m === 'DELETE') { api_fcm_unregister($uid); return; }

    if ($p === '/api/groups'         && $m === 'POST') { api_create_group($uid); return; }
    if ($p === '/api/groups/peek'    && $m === 'GET')  { api_peek_group($uid); return; }
    if ($p === '/api/groups/join'    && $m === 'POST') { api_join_group($uid); return; }
    if ($p === '/api/groups/invites' && $m === 'GET')  { api_get_group_invites($uid); return; }
    if (preg_match('#^/api/groups/(\d+)$#', $p, $t)            && $m === 'GET')  { api_get_group($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/groups/(\d+)/leave$#', $p, $t)      && $m === 'POST') { api_leave_group($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/groups/(\d+)/invite$#', $p, $t)     && $m === 'POST') { api_invite_group($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/groups/(\d+)/respond$#', $p, $t)    && $m === 'POST') { api_respond_invite($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/groups/(\d+)/pending$#', $p, $t)    && $m === 'GET')  { api_get_pending($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/groups/(\d+)/approve$#', $p, $t)    && $m === 'POST') { api_approve_member($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/groups/(\d+)/role$#', $p, $t)       && $m === 'PUT')  { api_set_role($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/groups/(\d+)/members/(\d+)$#', $p, $t) && $m === 'DELETE') { api_remove_member($uid, (int)$t[1], (int)$t[2]); return; }

    // 朋友圈
    if ($p === '/api/moments/bg' && $m === 'GET') { api_get_moment_bg($uid); return; }
    if ($p === '/api/moments/bg' && $m === 'PUT') { api_put_moment_bg($uid); return; }
    if ($p === '/api/moments/privacy' && $m === 'GET') { api_get_moment_privacy($uid); return; }
    if ($p === '/api/moments/privacy' && $m === 'PUT') { api_put_moment_privacy($uid); return; }
    if ($p === '/api/moments' && $m === 'GET') { api_get_moments($uid); return; }
    if ($p === '/api/moments' && $m === 'POST') { api_publish_moment($uid); return; }

    if (preg_match('#^/api/moments/(\d+)/visibility$#', $p, $t) && $m === 'PUT') { api_update_moment_visibility($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/moments/(\d+)$#', $p, $t) && $m === 'DELETE') { api_delete_moment($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/moments/(\d+)/like$#', $p, $t) && $m === 'POST') { api_like_moment($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/moments/(\d+)/pin$#', $p, $t) && $m === 'POST') { api_pin_moment($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/moments/(\d+)/comment$#', $p, $t) && $m === 'POST') { api_comment_moment($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/moments/(\d+)/comment/(\d+)$#', $p, $t) && $m === 'DELETE') { api_delete_moment_comment($uid, (int)$t[1], (int)$t[2]); return; }

    // 群消息：撤回/编辑须先于 messages 匹配
    if (preg_match('#^/api/gmsgs/(\d+)/(\d+)$#', $p, $t)        && $m === 'DELETE') { api_recall_group_msg($uid, (int)$t[1], (int)$t[2]); return; }
    if (preg_match('#^/api/gmsgs/(\d+)/(\d+)$#', $p, $t)        && $m === 'PUT')    { api_edit_group_msg($uid, (int)$t[1], (int)$t[2]); return; }
    if (preg_match('#^/api/gmsgs/(\d+)/messages$#', $p, $t)     && $m === 'GET')    { api_get_group_msgs($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/gmsgs/(\d+)/messages$#', $p, $t)     && $m === 'POST')   { api_send_group_msg($uid, (int)$t[1]); return; }
    if (preg_match('#^/api/gmsgs/(\d+)/poll$#', $p, $t)         && $m === 'GET')    { api_poll_group_msgs($uid, (int)$t[1]); return; }

    if (($p === '/api/upload/imgbb' || $p === '/api/upload/image') && $m === 'POST') { api_upload_imgbb($uid); return; }

    // AI 对话
    if ($p === '/api/ai/messages' && $m === 'GET')  { api_ai_messages($uid); return; }
    if ($p === '/api/ai/new'      && $m === 'POST') { api_ai_new($uid); return; }

    err_out('接口不存在', 404);
}

/* ──────────────── 朋友圈自动建表辅助 ──────────────── */

/* ──────────────── 朋友圈 ──────────────── */
function api_get_moments(int $uid): void {
    $pdo = db();
    $page = max(1, (int)($_GET['page'] ?? 1));
    $onlyPinned = !empty($_GET['pinned']);
    $limit = $onlyPinned ? 50 : 20;
    $offset = ($page - 1) * $limit;
    /* 可选参数 user_id：只看某人的动态；pinned=1：只看置顶动态（权限过滤逻辑不变，自动生效） */
    $targetUid = (int)($_GET['user_id'] ?? 0);
    $extra = ($targetUid > 0 ? ' AND m.user_id = ' . $targetUid : '')
           . ($onlyPinned ? ' AND m.pinned = 1' : '');
    $st = $pdo->prepare("
        SELECT m.*, u.username, u.account_id, u.avatar, u.gender
        FROM moments m
        JOIN users u ON m.user_id = u.id
        WHERE (
            m.user_id = ?
            OR (
                (
                    m.visibility = 'public'
                    OR (m.visibility = 'partial_allow' AND EXISTS (
                        SELECT 1 FROM moment_visibilities mv
                        WHERE mv.moment_id = m.id AND mv.user_id = ?
                    ))
                    OR (m.visibility IN ('friends', 'partial_deny') AND m.user_id IN (
                        SELECT addressee_id FROM friendships WHERE requester_id = ? AND status='accepted'
                        UNION ALL
                        SELECT requester_id FROM friendships WHERE addressee_id = ? AND status='accepted'
                    ) AND (m.visibility = 'friends' OR NOT EXISTS (
                        SELECT 1 FROM moment_visibilities mv
                        WHERE mv.moment_id = m.id AND mv.user_id = ?
                    )))
                )
                AND NOT EXISTS (
                    SELECT 1 FROM moment_privacy mp
                    WHERE mp.user_id = m.user_id AND mp.target_id = ? AND mp.mode = 'deny'
                )
                AND (
                    NOT EXISTS (
                        SELECT 1 FROM moment_privacy mp
                        WHERE mp.user_id = m.user_id AND mp.mode = 'allow'
                    )
                    OR EXISTS (
                        SELECT 1 FROM moment_privacy mp
                        WHERE mp.user_id = m.user_id AND mp.target_id = ? AND mp.mode = 'allow'
                    )
                )
            )
        ){$extra}
        ORDER BY m.id DESC
        LIMIT $limit OFFSET $offset
    ");

    $st->execute([$uid, $uid, $uid, $uid, $uid, $uid, $uid]);
    $moments = $st->fetchAll();
    /* 性能优化：批量查询所有动态的点赞/评论/可见名单，替代逐条动态查询（N+1） */
    $mids = array_map(function($x){ return (int)$x['id']; }, $moments);
    $likesMap = []; $commentsMap = []; $visMap = [];
    if ($mids) {
        $in = implode(',', array_fill(0, count($mids), '?'));
        $lst = $pdo->prepare("SELECT ml.moment_id, u.username FROM moment_likes ml JOIN users u ON ml.user_id=u.id WHERE ml.moment_id IN ($in)");
        $lst->execute($mids);
        foreach ($lst->fetchAll() as $row) { $likesMap[(int)$row['moment_id']][] = $row['username']; }

        $cst = $pdo->prepare("SELECT c.id, c.moment_id, c.user_id, c.content, c.image, u.username FROM moment_comments c JOIN users u ON c.user_id=u.id WHERE c.moment_id IN ($in) ORDER BY c.id ASC");
        $cst->execute($mids);
        foreach ($cst->fetchAll() as $row) { $commentsMap[(int)$row['moment_id']][] = $row; }

        $vst = $pdo->prepare("SELECT moment_id, user_id FROM moment_visibilities WHERE moment_id IN ($in)");
        $vst->execute($mids);
        foreach ($vst->fetchAll() as $row) { $visMap[(int)$row['moment_id']][] = (int)$row['user_id']; }
    }
    $res = [];
    foreach ($moments as $m) {
        $mid = (int)$m['id'];
        $likes = $likesMap[$mid] ?? [];
        $comments = $commentsMap[$mid] ?? [];
        $target_users = $visMap[$mid] ?? [];

        $res[] = [
            'id' => (int)$m['id'],
            'user' => [
                'id' => (int)$m['user_id'], 'username' => $m['username'], 'account_id' => $m['account_id'],
                'avatar' => $m['avatar'], 'gender' => $m['gender']
            ],
            'content' => $m['content'],
            'images' => $m['images'] ? json_decode($m['images'], true) : [],
            	'visibility' => $m['visibility'],
				'pinned' => (int)($m['pinned'] ?? 0),
				'target_users' => array_map('intval', $target_users),

            'created_at' => (int)$m['created_at'],
            'likes' => $likes,
            'comments' => $comments
        ];
    }
    json_out($res);
}

function api_update_moment_visibility(int $uid, int $mid): void {
    $b = body();
    $visibility = (string)($b['visibility'] ?? 'friends');
    $target_users = $b['target_users'] ?? [];
    if (!in_array($visibility, ['public', 'friends', 'partial_allow', 'partial_deny', 'private'])) {
        $visibility = 'friends';
    }
    $pdo = db();
    $st = $pdo->prepare("SELECT user_id FROM moments WHERE id=?");
    $st->execute([$mid]);
    if ((int)$st->fetchColumn() !== $uid) err_out('无权修改', 403);

    $pdo->prepare("UPDATE moments SET visibility=? WHERE id=?")->execute([$visibility, $mid]);
    $pdo->prepare("DELETE FROM moment_visibilities WHERE moment_id=?")->execute([$mid]);
    if (!empty($target_users)) {
        $ins = $pdo->prepare("INSERT INTO moment_visibilities (moment_id, user_id) VALUES (?, ?)");
        foreach ($target_users as $tu) {
            $ins->execute([$mid, (int)$tu]);
        }
    }
    json_out(['ok' => true]);
}

function api_pin_moment(int $uid, int $mid): void {
	$pdo = db();
	$st = $pdo->prepare("SELECT user_id FROM moments WHERE id=?");
	$st->execute([$mid]);
	if ((int)$st->fetchColumn() !== $uid) err_out('无权操作', 403);
	$pdo->prepare("UPDATE moments SET pinned = 1 - pinned WHERE id=?")->execute([$mid]);
	$chk = $pdo->prepare("SELECT pinned FROM moments WHERE id=?");
	$chk->execute([$mid]);
	json_out(['ok' => true, 'pinned' => (bool)(int)$chk->fetchColumn()]);
}

function api_publish_moment(int $uid): void {
    $b = body();

    if (!captcha_verify($b['captcha_token'] ?? null, $b['captcha_code'] ?? null)) {
        err_out('人机验证失败，请刷新验证码后重试');
    }

    $content = trim((string)($b['content'] ?? ''));
    // ... 以下保持原样
    $images = $b['images'] ?? [];
    $visibility = (string)($b['visibility'] ?? 'friends');
    $target_users = $b['target_users'] ?? [];
    
    if ($content === '' && empty($images)) err_out('内容和图片不能同时为空');
    if (!is_array($images) || count($images) > 9) err_out('图片最多上传9张');
    if (!in_array($visibility, ['public', 'friends', 'partial_allow', 'partial_deny', 'private'])) {
        $visibility = 'friends';
    }
    $pdo = db();
    $st = $pdo->prepare("INSERT INTO moments (user_id, content, images, visibility, created_at) VALUES (?, ?, ?, ?, ?)");
    $st->execute([$uid, $content, json_encode($images, JSON_UNESCAPED_UNICODE), $visibility, time()]);
    $mid = (int)$pdo->lastInsertId();

    if (!empty($target_users)) {
        $ins = $pdo->prepare("INSERT INTO moment_visibilities (moment_id, user_id) VALUES (?, ?)");
        foreach ($target_users as $tu) {
            $ins->execute([$mid, (int)$tu]);
        }
    }
    json_out(['ok' => true]);
}

function api_like_moment(int $uid, int $mid): void {
    /* 权限校验：动态不存在 / 不可见（私密、不在可见名单、被全局名单过滤）一律拒绝 */
    if (!moment_visible_to($uid, $mid)) err_out('动态不存在或无权操作', 404);
    $pdo = db();
    $st = $pdo->prepare("SELECT 1 FROM moment_likes WHERE moment_id=? AND user_id=?");
    $st->execute([$mid, $uid]);
    if ($st->fetchColumn()) {
        $pdo->prepare("DELETE FROM moment_likes WHERE moment_id=? AND user_id=?")->execute([$mid, $uid]);
    } else {
        $pdo->prepare("INSERT INTO moment_likes (moment_id, user_id) VALUES (?, ?)")->execute([$mid, $uid]);
    }
    json_out(['ok' => true]);
}

function api_comment_moment(int $uid, int $mid): void {
    /* 权限校验：与点赞一致，防止对私密 / 不可见 / 不存在的动态评论 */
    if (!moment_visible_to($uid, $mid)) err_out('动态不存在或无权操作', 404);
    $b = body();
    $content = trim((string)($b['content'] ?? ''));
    $image = trim((string)($b['image'] ?? ''));
    if ($content === '' && $image === '') err_out('评论和图片不能同时为空');
    $pdo = db();
    $pdo->prepare("INSERT INTO moment_comments (moment_id, user_id, content, image, created_at) VALUES (?, ?, ?, ?, ?)")
        ->execute([$mid, $uid, $content, $image, time()]);
    json_out(['ok' => true]);
}

function api_delete_moment(int $uid, int $mid): void {
    $pdo = db();
    $st = $pdo->prepare("SELECT user_id FROM moments WHERE id=?");
    $st->execute([$mid]);
    if ((int)$st->fetchColumn() !== $uid) err_out('无权删除', 403);
    
    $pdo->prepare("DELETE FROM moments WHERE id=?")->execute([$mid]);
    $pdo->prepare("DELETE FROM moment_likes WHERE moment_id=?")->execute([$mid]);
    $pdo->prepare("DELETE FROM moment_comments WHERE moment_id=?")->execute([$mid]);
    $pdo->prepare("DELETE FROM moment_visibilities WHERE moment_id=?")->execute([$mid]);
    json_out(['ok' => true]);
}

function api_delete_moment_comment(int $uid, int $mid, int $cid): void {
    $pdo = db();
    $st = $pdo->prepare("SELECT user_id, moment_id FROM moment_comments WHERE id=?");
    $st->execute([$cid]);
    $c = $st->fetch();
    if (!$c || (int)$c['moment_id'] !== $mid) err_out('评论不存在', 404);
    
    $mst = $pdo->prepare("SELECT user_id FROM moments WHERE id=?");
    $mst->execute([$mid]);
    $momentOwner = (int)$mst->fetchColumn();

    if ((int)$c['user_id'] !== $uid && $momentOwner !== $uid) err_out('无权删除', 403);

    $pdo->prepare("DELETE FROM moment_comments WHERE id=?")->execute([$cid]);
    json_out(['ok' => true]);
}

/* ──────────────── 朋友圈背景图 ──────────────── */

	function api_get_moment_bg(int $uid): void {
		$target = (int)($_GET['user_id'] ?? 0);
		if ($target <= 0) $target = $uid;
		$st = db()->prepare('SELECT moment_bg FROM users WHERE id=? LIMIT 1');
		$st->execute([$target]);
		json_out(['bg' => (string)$st->fetchColumn()]);
	}

	function api_put_moment_bg(int $uid): void {
		$b = body();
		$bg = trim((string)($b['bg'] ?? ''));
		    if (mb_strlen($bg) > 255) err_out('背景图地址过长');
		    if ($bg !== '' && !filter_var($bg, FILTER_VALIDATE_URL)) err_out('背景图地址无效');
		    db()->prepare('UPDATE users SET moment_bg=? WHERE id=?')->execute([$bg, $uid]);
		    json_out(['ok' => true, 'bg' => $bg]);
		}

		/* ──────────────── 朋友圈全局可见性（不让谁看 / 只让谁看） ──────────────── */
		/* moment_privacy: user_id=作者, target_id=目标用户, mode='deny'(全局不可见) | 'allow'(仅此可见)
		   规则：deny 优先；allow 名单非空 → 只有名单内的人（和作者自己）能看到；否则 deny 名单内的人看不到 */

		function api_get_moment_privacy(int $uid): void
		{
		    $st = db()->prepare(
		        "SELECT p.target_id, p.mode, u.account_id, u.username, u.avatar, u.gender
		         FROM moment_privacy p JOIN users u ON u.id=p.target_id
		         WHERE p.user_id=? ORDER BY p.created_at ASC, p.target_id ASC"
		    );
		    $st->execute([$uid]);
		    $allow = [];
		    $deny = [];
		    foreach ($st->fetchAll() as $r) {
		        $u = [
		            'id' => (int)$r['target_id'],
		            'account_id' => $r['account_id'],
		            'username' => $r['username'],
		            'avatar' => $r['avatar'],
		            'gender' => $r['gender'],
		        ];
		        if ($r['mode'] === 'allow') $allow[] = $u; else $deny[] = $u;
		    }
		    json_out(['allow' => $allow, 'deny' => $deny]);
		}

		function api_put_moment_privacy(int $uid): void
		{
		    $b = body();
		    $norm = function ($arr) use ($uid): array {
		        $out = [];
		        if (!is_array($arr)) return $out;
		        foreach ($arr as $v) {
		            $id = (int)$v;
		            if ($id > 0 && $id !== $uid && !in_array($id, $out, true)) $out[] = $id;
		        }
		        return $out;
		    };
		    $deny = $norm($b['deny'] ?? []);
		    /* 两个名单互斥：同一用户不能同时出现在 allow 和 deny 中（deny 优先，避免主键冲突） */
		    $allow = array_values(array_diff($norm($b['allow'] ?? []), $deny));
		    $pdo = db();
		    $allIds = array_merge($allow, $deny);
		    $validSet = [];
		    if ($allIds) {
		        $in = implode(',', array_fill(0, count($allIds), '?'));
		        $vst = $pdo->prepare("SELECT id FROM users WHERE id IN ($in)");
		        $vst->execute($allIds);
		        foreach ($vst->fetchAll(PDO::FETCH_COLUMN) as $vid) $validSet[(int)$vid] = true;
		    }
		    $ins = $pdo->prepare('INSERT INTO moment_privacy(user_id,target_id,mode,created_at) VALUES(?,?,?,?)');
		    $now = time();
		    $pdo->beginTransaction();
		    try {
		        $pdo->prepare('DELETE FROM moment_privacy WHERE user_id=?')->execute([$uid]);
		        foreach ($allow as $id) { if (!empty($validSet[$id])) $ins->execute([$uid, $id, 'allow', $now]); }
		        foreach ($deny as $id) { if (!empty($validSet[$id])) $ins->execute([$uid, $id, 'deny', $now]); }
		        $pdo->commit();
		    } catch (Throwable $e) {
		        $pdo->rollBack();
		        throw $e;
		    }
		    json_out(['ok' => true]);
		}

		/* 依据作者的名单设置过滤当前用户可见的朋友圈（deny 优先于 allow；作者本人始终可见） */
		function moment_privacy_filter(array $moments, int $viewer): array
		{
		    if (!$moments) return $moments;
		    $authorIds = array_values(array_unique(array_map(fn($m) => (int)$m['user_id'], $moments)));
		    $in = implode(',', array_fill(0, count($authorIds), '?'));
		    $st = db()->prepare(
		        "SELECT user_id, target_id, mode FROM moment_privacy
		         WHERE user_id IN ($in) AND (mode='allow' OR target_id=?)"
		    );
		    $st->execute(array_merge($authorIds, [$viewer]));
		    $allowMap = [];
		    $denyMap = [];
		    foreach ($st->fetchAll() as $r) {
		        $aid = (int)$r['user_id'];
		        if ($r['mode'] === 'allow') $allowMap[$aid][] = (int)$r['target_id'];
		        elseif ((int)$r['target_id'] === $viewer) $denyMap[$aid] = true;
		    }
		        $out = [];
		        foreach ($moments as $m) {
		            $aid = (int)$m['user_id'];
		            if ($aid === $viewer) {
		                $out[] = $m;
		                continue;
		            }
		            if (!empty($denyMap[$aid])) continue;
		            if (!empty($allowMap[$aid]) && !in_array($viewer, $allowMap[$aid], true)) continue;
		            $out[] = $m;
		        }
		        return $out;
		    }

		    /* 单条动态可见性判断：可见返回该动态行，否则返回 null（不存在或无权限）。
		       供点赞 / 评论等写操作做权限校验，判定规则与 api_get_moments 完全一致：
		       作者本人始终可见；private 仅作者；public 所有人；friends 需好友；
		       partial_allow 仅名单内；partial_deny 好友且不在名单；最后再过一遍全局"不让谁看 / 只让谁看"名单（deny 优先） */
		    function moment_visible_to(int $uid, int $mid): ?array {
		        $st = db()->prepare('SELECT * FROM moments WHERE id=? LIMIT 1');
		        $st->execute([$mid]);
		        $m = $st->fetch();
		        if (!$m) return null;
		        $aid = (int)$m['user_id'];
		        if ($aid === $uid) return $m;
		        $vis = (string)($m['visibility'] ?? 'friends');
		        if ($vis === 'public') {
		            /* 所有人可见，继续走全局名单过滤 */
		        } elseif ($vis === 'friends') {
		            if (!are_friends($uid, $aid)) return null;
		        } elseif ($vis === 'partial_allow') {
		            $s2 = db()->prepare('SELECT 1 FROM moment_visibilities WHERE moment_id=? AND user_id=? LIMIT 1');
		            $s2->execute([$mid, $uid]);
		            if (!$s2->fetchColumn()) return null;
		        } elseif ($vis === 'partial_deny') {
		            if (!are_friends($uid, $aid)) return null;
		            $s3 = db()->prepare('SELECT 1 FROM moment_visibilities WHERE moment_id=? AND user_id=? LIMIT 1');
		            $s3->execute([$mid, $uid]);
		            if ($s3->fetchColumn()) return null;
		        } else {
		            return null;
		        }
		        /* 全局名单：deny 优先；若 allow 非空则仅 allow 内可见（单次查询完成） */
		        $pst = db()->prepare(
		            "SELECT
		                MAX(CASE WHEN mode='deny' AND target_id=? THEN 1 ELSE 0 END) AS is_denied,
		                MAX(CASE WHEN mode='allow' THEN 1 ELSE 0 END) AS has_allow,
		                MAX(CASE WHEN mode='allow' AND target_id=? THEN 1 ELSE 0 END) AS in_allow
		             FROM moment_privacy WHERE user_id=?"
		        );
		        $pst->execute([$uid, $uid, $aid]);
		        $pr = $pst->fetch();
		        if ($pr) {
		            if (!empty($pr['is_denied'])) return null;
		            if (!empty($pr['has_allow']) && empty($pr['in_allow'])) return null;
		        }
		        return $m;
		    }

		    /* ──────────────── AI 对话 ──────────────── */
function api_ai_messages(int $uid): void {
    $st = db()->prepare('SELECT id,role,content,reasoning,reasoning_seconds,image,created_at FROM ai_messages WHERE user_id=? ORDER BY id ASC');
    $st->execute([$uid]);
    json_out($st->fetchAll());
}
function api_ai_new(int $uid): void {
    $label = '新对话 ' . date('Y-m-d H:i');
    db()->prepare('INSERT INTO ai_messages(user_id,role,content,image,created_at) VALUES(?,?,?,?,?)')
        ->execute([$uid, 'system', $label, '', time()]);
    json_out(['ok' => true, 'label' => $label]);
}

/* ──────────────── AUTH ──────────────── */
function api_register(): void {
    if (!site_setting_bool('allow_register', true)) {
        err_out('站点已暂时关闭新用户注册', 403);
    }
    $b = body();

    if (!captcha_verify($b['captcha_token'] ?? null, $b['captcha_code'] ?? null)) {
        err_out('人机验证失败，请刷新验证码后重试');
    }

    $username = trim((string)($b['username'] ?? ''));
    // ... 以下保持原样
    $email    = strtolower(trim((string)($b['email'] ?? '')));
    $password = (string)($b['password'] ?? '');
    $gender   = (string)($b['gender'] ?? 'undisclosed');
    $country  = (string)($b['country'] ?? '');
    $region   = (string)($b['region'] ?? '');
    $aid      = trim((string)($b['account_id'] ?? ''));

    if ($username === '') err_out('请填写用户名');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) err_out('邮箱格式不正确');
    if (strlen($password) < 6) err_out('密码至少6位');
    if (mb_strlen($gender) > 32) err_out('性别内容过长');

    $pdo = db();
    $st = $pdo->prepare('SELECT 1 FROM users WHERE email=? LIMIT 1');
    $st->execute([$email]);
    if ($st->fetchColumn()) err_out('该邮箱已注册');

    if ($aid === '') {
        for ($i = 0; $i < 30; $i++) {
            $c = gen_aid();
            $s = $pdo->prepare('SELECT 1 FROM users WHERE account_id=? LIMIT 1');
            $s->execute([$c]);
            if (!$s->fetchColumn()) { $aid = $c; break; }
        }
    } else {
        $aid = strtolower($aid);
        if (!preg_match('/^[a-z0-9_-]{4,20}$/', $aid)) err_out('账号ID格式错误');
        $s = $pdo->prepare('SELECT 1 FROM users WHERE account_id=? LIMIT 1');
        $s->execute([$aid]);
        if ($s->fetchColumn()) err_out('账号ID已被使用');
    }

    $ph  = password_hash($password, PASSWORD_DEFAULT);
    $now = time();
    $ins = $pdo->prepare(
        'INSERT INTO users(account_id,username,email,password_hash,gender,country,region,created_at)
         VALUES(?,?,?,?,?,?,?,?)'
    );
    $ins->execute([$aid, $username, $email, $ph, $gender, $country, $region, $now]);
    $uid = (int)$pdo->lastInsertId();

    json_out(['token' => jwt_encode(['uid' => $uid]), 'user' => fetch_user_full($uid)]);
}

function api_login(): void {
    $b = body();

    if (!captcha_verify($b['captcha_token'] ?? null, $b['captcha_code'] ?? null)) {
        err_out('人机验证失败，请刷新验证码后重试');
    }

    $login    = trim((string)($b['login'] ?? ''));
    // ... 以下保持原样
    $password = (string)($b['password'] ?? '');
    if ($login === '' || $password === '') err_out('请填写账号和密码');

    $low = strtolower($login);
    $rlKey = 'login|' . client_ip() . '|' . $low;
    $maxAttempts = site_setting_int('login_max_attempts', 8, 3, 100);
    if (rl_count($rlKey, 900) >= $maxAttempts) err_out('尝试次数过多，请 15 分钟后再试', 429);
    $st = db()->prepare('SELECT * FROM users WHERE account_id=? OR email=? LIMIT 1');
    $st->execute([$low, $low]);
    $u = $st->fetch();
    if (!$u || !password_verify($password, $u['password_hash'])) {
        rl_add($rlKey, 900);
        err_out('账号或密码错误', 401);
    }
    rl_clear($rlKey);

    json_out([
        'token' => jwt_encode(['uid' => (int)$u['id']]),
        'user'  => [
            'id' => (int)$u['id'], 'account_id' => $u['account_id'], 'username' => $u['username'],
            'email' => $u['email'], 'gender' => $u['gender'], 'country' => $u['country'],
            'region' => $u['region'], 'avatar' => $u['avatar'] ?? '', 'bio' => $u['bio'] ?? '',
            'created_at' => (int)$u['created_at'],
        ],
    ]);
}

function api_put_password(int $uid): void {
    $b = body();
    $oldPwd = (string)($b['old_password'] ?? '');
    $newPwd = (string)($b['new_password'] ?? '');
    if ($oldPwd === '') err_out('请输入当前密码');
    if (strlen($newPwd) < 6) err_out('新密码至少6位');
    if (strlen($newPwd) > 128) err_out('新密码过长');
    if ($oldPwd === $newPwd) err_out('新密码不能与当前密码相同');
    $st = db()->prepare('SELECT password_hash FROM users WHERE id=? LIMIT 1');
    $st->execute([$uid]);
    $hash = (string)$st->fetchColumn();
    if ($hash === '' || !password_verify($oldPwd, $hash)) err_out('当前密码错误', 401);
    $newHash = password_hash($newPwd, PASSWORD_DEFAULT);
    db()->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([$newHash, $uid]);
    json_out(['ok' => true]);
}
function api_get_me(int $uid): void {
    $u = fetch_user_full($uid);
    $u ? json_out($u) : err_out('用户不存在', 404);
}

function api_put_me(int $uid): void {
    $b   = body();
    $pdo = db();
    $sets = [];
    $vals = [];

    if (array_key_exists('account_id', $b)) {
        $aid = strtolower(trim((string)$b['account_id']));
        if ($aid === '') err_out('账号ID不能为空');
        if (!preg_match('/^[a-z0-9_-]{4,20}$/', $aid)) err_out('账号ID格式错误（4-20位字母、数字、下划线或连字符）');
        $s = $pdo->prepare('SELECT 1 FROM users WHERE account_id=? AND id<>? LIMIT 1');
        $s->execute([$aid, $uid]);
        if ($s->fetchColumn()) err_out('账号ID已被使用');
        $sets[] = 'account_id=?';
        $vals[] = $aid;
    }

    if (array_key_exists('username', $b)) {
        $un = trim((string)$b['username']);
        if ($un === '') err_out('用户名不能为空');
        if (mb_strlen($un) > 64) err_out('用户名过长');
        $sets[] = 'username=?';
        $vals[] = $un;
    }

    if (array_key_exists('bio', $b)) {
        $bio = trim((string)$b['bio']);
        if (mb_strlen($bio) > 160) err_out('个性签名不能超过160字');
        $sets[] = 'bio=?';
        $vals[] = $bio;
    }

    foreach (['gender', 'country', 'region', 'avatar'] as $c) {
        if (array_key_exists($c, $b)) {
            $val = (string)$b[$c];
            if ($c === 'avatar' && mb_strlen($val) > 255) err_out('头像地址过长');
            if ($c === 'gender' && mb_strlen($val) > 32)  err_out('性别内容过长');
            $sets[] = "$c=?";
            $vals[] = $val;
        }
    }

    if (!$sets) err_out('无更新字段');
    $vals[] = $uid;
    $st = $pdo->prepare('UPDATE users SET ' . implode(',', $sets) . ' WHERE id=?');
    $st->execute($vals);
    api_get_me($uid);
}

function api_search_user(int $uid): void {
    $q = strtolower(trim((string)($_GET['q'] ?? '')));
    if ($q === '') err_out('请输入账号ID');
    $st = db()->prepare('SELECT id,account_id,username,gender,country,region,avatar,bio FROM users WHERE account_id=? LIMIT 1');
    $st->execute([$q]);
    $u = $st->fetch();
    if (!$u) err_out('用户不存在', 404);
    if ((int)$u['id'] === $uid) err_out('这是你自己的账号');
    $u['friendship'] = friendship_between($uid, (int)$u['id']);
    $bs = db()->prepare('SELECT 1 FROM blocked_users WHERE user_id=? AND blocked_id=? LIMIT 1');
    $bs->execute([$uid, (int)$u['id']]);
    $u['blocked'] = (bool)$bs->fetchColumn();
    json_out($u);
}
function api_get_user(int $uid, int $targetId): void {
    $st = db()->prepare('SELECT id,account_id,username,gender,country,region,avatar,bio,created_at FROM users WHERE id=? LIMIT 1');
    $st->execute([$targetId]);
    $u = $st->fetch();
    if (!$u) err_out('用户不存在', 404);
    $u['friendship'] = friendship_between($uid, $targetId);
    json_out($u);
}

/* ──────────────── 好友「成为好友的时间」accepted_at ────────────────
   friendships.created_at 只是“发出申请”的时间；对方可能几天后才同意。会话列表要按“成为好友的时间”排序，
   所以单独记一个 accepted_at。列不存在时（第一次运行）自动补上，之后零开销：
   只有遇到「未知列」(MySQL 1054) 才会执行一次 ALTER，不会每个请求都去查表结构。
   老好友没有 accepted_at，读取时退回用 created_at（申请时间）。 */
function is_unknown_column(Throwable $e): bool {
    return db_is_unknown_column($e);
}
function ensure_friend_accepted_col(): void {
    mig_col(db(), 'friendships', 'accepted_at', 'accepted_at BIGINT NULL DEFAULT NULL');
}
/* 把一条好友关系标记为已同意，并记录同意时间 */
function friend_mark_accepted(int $fid): void {
    $sql = "UPDATE friendships SET status='accepted', accepted_at=? WHERE id=?";
    try {
        db()->prepare($sql)->execute([time(), $fid]);
    } catch (Throwable $e) {
        if (!is_unknown_column($e)) throw $e;
        ensure_friend_accepted_col();
        db()->prepare($sql)->execute([time(), $fid]);
    }
}

function friendship_between(int $a, int $b): ?array {
    $st = db()->prepare(
        'SELECT id,status,requester_id FROM friendships
         WHERE (requester_id=? AND addressee_id=?) OR (requester_id=? AND addressee_id=?) LIMIT 1'
    );
    $st->execute([$a, $b, $b, $a]);
    return $st->fetch() ?: null;
}

/* ──────────────── FRIENDS ──────────────── */
function api_get_friends(int $uid): void {
    $st = db()->prepare(
        "SELECT * FROM (
            SELECT u.id,u.account_id,u.username,u.gender,u.country,u.region,u.avatar,u.bio,f.remark AS remark
            FROM friendships f JOIN users u ON u.id = f.addressee_id
            WHERE f.requester_id=? AND f.status='accepted'
            UNION ALL
            SELECT u.id,u.account_id,u.username,u.gender,u.country,u.region,u.avatar,u.bio,f.remark_rev AS remark
            FROM friendships f JOIN users u ON u.id = f.requester_id
            WHERE f.addressee_id=? AND f.status='accepted'
         ) t ORDER BY username"
    );
    $st->execute([$uid, $uid]);

    json_out($st->fetchAll());
}

function api_get_friend_reqs(int $uid): void {
    $st = db()->prepare(
        "SELECT f.id,f.created_at,u.id AS user_id,u.account_id,u.username,u.gender,u.country,u.region,u.avatar
         FROM friendships f JOIN users u ON u.id=f.requester_id
         WHERE f.addressee_id=? AND f.status='pending' ORDER BY f.created_at DESC"
    );
    $st->execute([$uid]);
    json_out($st->fetchAll());
}

function api_send_friend_req(int $uid): void {
    $b = body();
    $target = (int)($b['target_id'] ?? 0);
    if (!$target || $target === $uid) err_out('无效目标');
    $st = db()->prepare('SELECT 1 FROM users WHERE id=? LIMIT 1');
    $st->execute([$target]);
    if (!$st->fetchColumn()) err_out('用户不存在', 404);
    /* 拉黑校验：任一方拉黑对方，均不允许发送好友申请 */
    $blk = db()->prepare('SELECT 1 FROM blocked_users WHERE (user_id=? AND blocked_id=?) OR (user_id=? AND blocked_id=?) LIMIT 1');
    $blk->execute([$uid, $target, $target, $uid]);
    if ($blk->fetchColumn()) err_out('无法向该用户发送好友申请');
    $ex = friendship_between($uid, $target);
    if ($ex && $ex['status'] === 'accepted') err_out('已经是好友');
    if ($ex && $ex['status'] === 'pending') {
        if ((int)$ex['requester_id'] === $target) {
            friend_mark_accepted((int)$ex['id']);
            notify_users([$uid, $target], 'crg');
            json_out(['ok' => true, 'auto_accepted' => true]);
        }
        err_out('申请已发送');
    }
    /* 修复重复行：走到这里说明旧关系只会是 rejected 等历史残留。
       先清掉两人之间的全部旧记录（含历史产生的重复行），再插入唯一一条 pending，
       避免 friendship_between 的 LIMIT 1 取到旧行导致状态显示不稳定 */
    db()->prepare("DELETE FROM friendships WHERE (requester_id=? AND addressee_id=?) OR (requester_id=? AND addressee_id=?)")
        ->execute([$uid, $target, $target, $uid]);
    $ins = db()->prepare("INSERT INTO friendships(requester_id,addressee_id,status,created_at) VALUES(?,?,'pending',?)");
    $ins->execute([$uid, $target, time()]);
    notify_users([$target], 'r');
    json_out(['ok' => true]);
}


function api_respond_friend(int $uid, int $fid): void {
    $b = body();
    $action = (string)($b['action'] ?? '');
    if (!in_array($action, ['accept', 'reject'], true)) err_out('无效操作');
    $st = db()->prepare("SELECT requester_id FROM friendships WHERE id=? AND addressee_id=? AND status='pending' LIMIT 1");
    $st->execute([$fid, $uid]);
    $requester = (int)$st->fetchColumn();
    if (!$requester) err_out('申请不存在', 404);
    if ($action === 'accept') {
        friend_mark_accepted($fid);
    } else {
        db()->prepare("UPDATE friendships SET status='rejected' WHERE id=?")->execute([$fid]);
    }
    notify_users([$uid, $requester], 'crg');
    json_out(['ok' => true]);
}

function api_delete_friend(int $uid, int $fid): void {
    $st = db()->prepare(
        "DELETE FROM friendships
         WHERE ((requester_id=? AND addressee_id=?) OR (requester_id=? AND addressee_id=?)) AND status='accepted'"
    );
    $st->execute([$uid, $fid, $fid, $uid]);
    notify_users([$uid, $fid], 'crg');
    json_out(['ok' => true]);
}
/* ──────────────── 好友备注 ──────────────── */

function api_set_remark(int $uid, int $fid): void {
    $b = body();
    $remark = trim((string)($b['remark'] ?? ''));
    if (mb_strlen($remark) > 32) err_out('备注最多32个字');
    if (!are_friends($uid, $fid)) err_out('只能给好友设置备注', 403);
    /* remark: 发起方对对方的备注；remark_rev: 接收方对对方的备注（各自独立互不影响） */
    db()->prepare(
        "UPDATE friendships SET remark=(CASE WHEN requester_id=? THEN ? ELSE remark END), remark_rev=(CASE WHEN addressee_id=? THEN ? ELSE remark_rev END) WHERE ((requester_id=? AND addressee_id=?) OR (requester_id=? AND addressee_id=?)) AND status='accepted'"
    )->execute([$uid, $remark, $uid, $remark, $uid, $fid, $fid, $uid]);
    json_out(['ok' => true, 'remark' => $remark]);
}

/* ──────────────── 拉黑好友 ──────────────── */

function api_get_blocked(int $uid): void {
    $st = db()->prepare(
        "SELECT u.id,u.account_id,u.username,u.gender,u.avatar,b.created_at AS blocked_at
         FROM blocked_users b JOIN users u ON u.id=b.blocked_id
         WHERE b.user_id=? ORDER BY b.created_at DESC"
    );
    $st->execute([$uid]);
    json_out($st->fetchAll());
}

function api_block_friend(int $uid): void {
    $b = body();
    $target = (int)($b['target_id'] ?? 0);
    if (!$target || $target === $uid) err_out('无效目标');
    $st = db()->prepare('SELECT 1 FROM users WHERE id=? LIMIT 1');
    $st->execute([$target]);
    if (!$st->fetchColumn()) err_out('用户不存在', 404);
    $pdo = db();
    /* 拉黑同时删除好友关系（含待处理申请） */
    $pdo->prepare("DELETE FROM friendships WHERE (requester_id=? AND addressee_id=?) OR (requester_id=? AND addressee_id=?)")
        ->execute([$uid, $target, $target, $uid]);
    db_upsert('blocked_users', [
        'user_id'    => $uid,
        'blocked_id' => $target,
        'created_at' => time(),
    ], ['user_id', 'blocked_id'], ['created_at']);
    notify_users([$uid, $target], 'crg');
    json_out(['ok' => true]);
}

function api_unblock_friend(int $uid, int $target): void {
    db()->prepare('DELETE FROM blocked_users WHERE user_id=? AND blocked_id=?')->execute([$uid, $target]);
    json_out(['ok' => true]);
}

/* ──────────────── 消息引用辅助 ──────────────── */
/* 引用内容快照：图片消息显示 [图片]，文本截断 100 字 */
function quote_snippet(string $c): string {
    if (preg_match('/^\[img\].*\[\/img\]$/s', trim($c))) return '[图片]';
    return mb_substr(trim($c), 0, 100);
}

/* 校验被引消息确实属于当前会话且未撤回，生成引用 JSON；不合法返回 null */
function build_quote_json(string $type, int $qid, int $uid, int $cid): ?string {
    if ($qid <= 0) return null;
    $pdo = db();
    if ($type === 'private') {
        $st = $pdo->prepare('SELECT m.id,m.sender_id,m.receiver_id,m.content,m.status,u.username FROM messages m JOIN users u ON u.id=m.sender_id WHERE m.id=? LIMIT 1');
        $st->execute([$qid]);
        $m = $st->fetch();
        if (!$m || $m['status'] === 'recalled') return null;
        $s = (int)$m['sender_id'];
        $r = (int)$m['receiver_id'];
        if (!(($s === $uid && $r === $cid) || ($s === $cid && $r === $uid))) return null;
    } else {
        $st = $pdo->prepare('SELECT m.id,m.sender_id,m.group_id,m.content,m.status,u.username FROM group_messages m JOIN users u ON u.id=m.sender_id WHERE m.id=? LIMIT 1');
        $st->execute([$qid]);
        $m = $st->fetch();
        if (!$m || (int)$m['group_id'] !== $cid || $m['status'] === 'recalled') return null;
    }
    return json_encode([
        'msg_id'      => (int)$m['id'],
        'sender_id'   => (int)$m['sender_id'],
        'sender_name' => $m['username'],
        'content'     => quote_snippet((string)$m['content']),
    ], JSON_UNESCAPED_UNICODE);
}

/* ──────────────── 私聊消息 ──────────────── */
function api_get_msgs(int $uid, int $fid): void {
    if (!are_friends($uid, $fid)) err_out('无权限', 403);
    $page = max(1, (int)($_GET['page'] ?? 1));
    $lim  = app_page_size();
    $off  = ($page - 1) * $lim;
    $need = $off + $lim + 1;

    $cols = 'id,sender_id,receiver_id,content,quote,edited_content,status,created_at';
    $st = db()->prepare(
        "SELECT * FROM (
            SELECT * FROM (SELECT $cols FROM messages WHERE sender_id=? AND receiver_id=? ORDER BY id DESC LIMIT $need) a
            UNION ALL
            SELECT * FROM (SELECT $cols FROM messages WHERE sender_id=? AND receiver_id=? ORDER BY id DESC LIMIT $need) b
         ) t ORDER BY id DESC LIMIT " . ($lim + 1) . " OFFSET $off"
    );
    $st->execute([$uid, $fid, $fid, $uid]);
    $rows = $st->fetchAll();
    $more = count($rows) > $lim;
    if ($more) array_pop($rows);
    $lastEventId = ($page === 1) ? (int)db()->query('SELECT COALESCE(MAX(id),0) FROM msg_events')->fetchColumn() : 0;
    json_out(['messages' => array_reverse($rows), 'page' => $page, 'has_more' => $more, 'last_event_id' => $lastEventId]);
}

function api_poll_msgs(int $uid, int $fid): void {
    if (!are_friends($uid, $fid)) err_out('无权限', 403);
    $after = (int)($_GET['after'] ?? 0);
    $afterEvent = (int)($_GET['afterEvent'] ?? 0);

    $cols = 'id,sender_id,receiver_id,content,quote,edited_content,status,created_at';
    $st = db()->prepare(
        "SELECT * FROM (
            SELECT $cols FROM messages WHERE sender_id=? AND receiver_id=? AND id>?
            UNION ALL
            SELECT $cols FROM messages WHERE sender_id=? AND receiver_id=? AND id>?
         ) t ORDER BY id ASC"
    );
    $st->execute([$uid, $fid, $after, $fid, $uid, $after]);

    $ev = db()->prepare(
        "SELECT e.id,e.msg_id,e.event_type,e.new_content FROM msg_events e
         JOIN messages m ON m.id=e.msg_id
         WHERE e.table_name='messages' AND e.id>?
           AND ((m.sender_id=? AND m.receiver_id=?) OR (m.sender_id=? AND m.receiver_id=?))
         ORDER BY e.id ASC"
    );
    $ev->execute([$afterEvent, $uid, $fid, $fid, $uid]);

    json_out(['messages' => $st->fetchAll(), 'events' => $ev->fetchAll()]);
}

function api_send_msg(int $uid, int $fid): void {
    $b = body();
    $content = trim((string)($b['content'] ?? ''));
    if ($content === '') err_out('消息不能为空');
    $maxLen = site_setting_int('msg_max_len', 2000, 100, 20000);
    if (mb_strlen($content) > $maxLen) err_out('消息过长');
    if (!are_friends($uid, $fid)) err_out('无权限', 403);
    $pdo = db();
    $quoteJson = build_quote_json('private', (int)($b['quote_msg_id'] ?? 0), $uid, $fid);
    $now = time();
    $ins = $pdo->prepare('INSERT INTO messages(sender_id,receiver_id,content,quote,created_at) VALUES(?,?,?,?,?)');
    $ins->execute([$uid, $fid, $content, $quoteJson, $now]);
    $id = (int)$pdo->lastInsertId();
    $row = [
        'id'             => $id,
        'sender_id'      => $uid,
        'receiver_id'    => $fid,
        'content'        => $content,
        'quote'          => $quoteJson,
        'edited_content' => null,
        'status'         => 'normal',
        'created_at'     => $now,
    ];
    $senderName = (string)($pdo->query('SELECT username FROM users WHERE id=' . $uid . ' LIMIT 1')->fetchColumn() ?: '新消息');
    $pushBody = preg_match('/^\[img\].*\[\/img\]$/s', trim($content)) ? '[图片]' : mb_substr($content, 0, 60);
    notify_users([$uid], 'c');
    notify_users([$fid], 'c', [
        'title'     => $senderName,
        'body'      => $pushBody,
        'sender_id' => $uid,
        'chat_type' => 'private',
        'chat_id'   => $uid,
    ]);
    json_out_then($row, function () use ($uid, $fid, $content, $senderName, $pushBody) {
        trigger_push_notification($uid, $fid, $content);
        $mt = db()->prepare("SELECT 1 FROM chat_flags WHERE user_id=? AND chat_type='private' AND chat_id=? AND muted=1 LIMIT 1");
        $mt->execute([$fid, $uid]);
        if (!$mt->fetchColumn()) {
            trigger_mobile_push($fid, $senderName, $pushBody, ['chat_type' => 'private', 'chat_id' => $uid]);
        }
    });
}

function api_recall_msg(int $uid, int $fid, int $msgId): void {
    $st = db()->prepare('SELECT * FROM messages WHERE id=? LIMIT 1');
    $st->execute([$msgId]);
    $msg = $st->fetch();
    if (!$msg) err_out('消息不存在', 404);
    if ((int)$msg['sender_id'] !== $uid) err_out('只能撤回自己的消息', 403);
    $okPair = ((int)$msg['sender_id'] === $uid && (int)$msg['receiver_id'] === $fid)
           || ((int)$msg['sender_id'] === $fid && (int)$msg['receiver_id'] === $uid);
    if (!$okPair) err_out('无权操作', 403);
    if ($msg['status'] === 'recalled') json_out(['ok' => true]);

    db()->prepare("UPDATE messages SET status='recalled' WHERE id=?")->execute([$msgId]);
    db()->prepare('INSERT INTO msg_events(table_name,msg_id,event_type,actor_id,created_at) VALUES(?,?,?,?,?)')
        ->execute(['messages', $msgId, 'recall', $uid, time()]);
    notify_users([$uid, $fid]);
    json_out(['ok' => true]);
}

function api_edit_msg(int $uid, int $fid, int $msgId): void {
    $b = body();
    $content = trim((string)($b['content'] ?? ''));
    if ($content === '') err_out('内容不能为空');
    $maxLen = site_setting_int('msg_max_len', 2000, 100, 20000);
    if (mb_strlen($content) > $maxLen) err_out('消息过长');
    $st = db()->prepare('SELECT * FROM messages WHERE id=? LIMIT 1');
    $st->execute([$msgId]);
    $msg = $st->fetch();
    if (!$msg) err_out('消息不存在', 404);
    if ((int)$msg['sender_id'] !== $uid) err_out('只能编辑自己的消息', 403);
    $okPair = ((int)$msg['sender_id'] === $uid && (int)$msg['receiver_id'] === $fid)
           || ((int)$msg['sender_id'] === $fid && (int)$msg['receiver_id'] === $uid);
    if (!$okPair) err_out('无权操作', 403);
    if ($msg['status'] === 'recalled') err_out('已撤回的消息不能编辑');
    if (preg_match('/^\[img\].*\[\/img\]$/s', trim((string)$msg['content']))) err_out('图片消息不能编辑');

    db()->prepare("UPDATE messages SET edited_content=?, status='edited' WHERE id=?")->execute([$content, $msgId]);
    db()->prepare('INSERT INTO msg_events(table_name,msg_id,event_type,new_content,actor_id,created_at) VALUES(?,?,?,?,?,?)')
        ->execute(['messages', $msgId, 'edit', $content, $uid, time()]);
    notify_users([$uid, $fid]);
    json_out(['ok' => true]);
}

/* ──────────────── 会话列表 ──────────────── */
function format_last_preview(?array $m, int $uid, bool $isGroup = false): ?string {
    if (!$m) return null;
    $status = (string)($m['status'] ?? '');
    if ($isGroup) {
        $who = ((int)$m['sender_id'] === $uid) ? '我' : ($m['sname'] ?? '?');
        if ($status === 'recalled') return $who . '撤回了一条消息';
        $txt = ($status === 'edited' && !empty($m['edited_content'])) ? (string)$m['edited_content'] : (string)$m['content'];
        if (preg_match('/^\[img\].*\[\/img\]$/s', trim($txt))) $txt = '[图片]';
        return $who . ': ' . $txt;
    }
    if ($status === 'recalled') return ((int)$m['sender_id'] === $uid ? '你' : '对方') . '撤回了一条消息';
    $txt = ($status === 'edited' && !empty($m['edited_content'])) ? (string)$m['edited_content'] : (string)$m['content'];
    if (preg_match('/^\[img\].*\[\/img\]$/s', trim($txt))) return '[图片]';
    return $txt;
}

function api_get_chats(int $uid): void {
    $pdo = db();
    $res = [];

    /* friend_since = 成为好友的时间（accepted_at；老数据没有就退回申请时间 created_at）。
       没聊过天的新好友用它参与会话列表排序。使用 UNION ALL 直接命中 idx_fr_req_addr / idx_fr_addr_req */
    $frSql = "SELECT u.id,u.account_id,u.username,u.gender,u.avatar,COALESCE(f.accepted_at, f.created_at) AS friend_since,f.remark AS remark
              FROM friendships f JOIN users u ON u.id = f.addressee_id
              WHERE f.requester_id=? AND f.status='accepted'
              UNION ALL
              SELECT u.id,u.account_id,u.username,u.gender,u.avatar,COALESCE(f.accepted_at, f.created_at) AS friend_since,f.remark_rev AS remark
              FROM friendships f JOIN users u ON u.id = f.requester_id
              WHERE f.addressee_id=? AND f.status='accepted'";
    try {
        $fr = $pdo->prepare($frSql);
        $fr->execute([$uid, $uid]);
    } catch (Throwable $e) {
        if (!is_unknown_column($e)) throw $e;
        ensure_friend_accepted_col();
        $fr = $pdo->prepare($frSql);
        $fr->execute([$uid, $uid]);
    }

    /* 性能优化：一次性取所有好友的最后一条私聊消息，替代逐个好友查询（N+1） */
    $frRows = $fr->fetchAll();
    $lastMsgMap = [];
    if ($frRows) {
        // 对每个聊天对象各取一次 MAX(id)：走 (sender_id,receiver_id,id) / (receiver_id,sender_id,id) 索引的松散扫描，
        // 不再用 OR + GROUP BY LEAST/GREATEST 扫描“我所有的消息”（消息越多越慢）
        $lm = $pdo->prepare(
            "SELECT m.sender_id, m.receiver_id, m.content, m.edited_content, m.status, m.created_at
             FROM messages m
             INNER JOIN (
                 SELECT MAX(id) AS mid FROM (
                     SELECT MAX(id) AS id, receiver_id AS peer FROM messages WHERE sender_id=? GROUP BY receiver_id
                     UNION ALL
                     SELECT MAX(id) AS id, sender_id   AS peer FROM messages WHERE receiver_id=? GROUP BY sender_id
                 ) x GROUP BY peer
             ) t ON m.id = t.mid"
        );
        $lm->execute([$uid, $uid]);
        foreach ($lm->fetchAll() as $mm) {
            $other = ((int)$mm['sender_id'] === $uid) ? (int)$mm['receiver_id'] : (int)$mm['sender_id'];
            $lastMsgMap[$other] = $mm;
        }
    }
    foreach ($frRows as $f) {
        $m = $lastMsgMap[(int)$f['id']] ?? null;
        $res[] = [
            'id' => (int)$f['id'],
            'account_id' => $f['account_id'],
            'username' => $f['username'],
            'gender' => $f['gender'],
            'avatar' => $f['avatar'],
            'remark' => $f['remark'] ?? '',
            'type' => 'private',
            'friend_since' => (int)($f['friend_since'] ?? 0),
            'last_message' => format_last_preview($m, $uid, false),
            'last_message_time' => isset($m['created_at']) ? (int)$m['created_at'] : null,
        ];
    }

    $grps = $pdo->prepare(
        "SELECT g.id,g.group_id,g.name,g.owner_id,gm.role,gm.created_at AS joined_at
         FROM `groups` g JOIN group_members gm ON gm.group_id=g.id
         WHERE gm.user_id=? AND gm.status='active'"
    );
    $grps->execute([$uid]);
    $grpRows = $grps->fetchAll();
    /* 一次性取所有群的最后一条消息（原来每个群一条查询：群越多，每次刷新会话列表越慢） */
    $grpLast = [];
    if ($grpRows) {
        $ids = array_map(fn($g) => (int)$g['id'], $grpRows);
        $in  = implode(',', $ids);   // 全是 (int) 转换后的数字，无注入风险
        $gl = $pdo->query(
            "SELECT m.group_id,m.content,m.edited_content,m.status,m.created_at,m.sender_id,u.username AS sname
             FROM group_messages m
             INNER JOIN (SELECT MAX(id) AS mid FROM group_messages WHERE group_id IN ($in) GROUP BY group_id) t ON m.id=t.mid
             JOIN users u ON u.id=m.sender_id"
        );
        foreach ($gl->fetchAll() as $r) $grpLast[(int)$r['group_id']] = $r;
    }
    foreach ($grpRows as $g) {
        $m = $grpLast[(int)$g['id']] ?? null;
        $res[] = [
            'id' => 'g' . (int)$g['id'], 'gid' => (int)$g['id'], 'group_id' => $g['group_id'],
            'username' => $g['name'], 'type' => 'group', 'role' => $g['role'],
            'owner_id' => (int)$g['owner_id'],
            'joined_at' => (int)($g['joined_at'] ?? 0),
            'last_message' => format_last_preview($m, $uid, true),
            'last_message_time' => isset($m['created_at']) ? (int)$m['created_at'] : null,
        ];
    }

        $fs = $pdo->prepare('SELECT chat_type, chat_id, pinned, muted FROM chat_flags WHERE user_id=?');
        $fs->execute([$uid]);
        $flagMap = [];
        foreach ($fs->fetchAll() as $f) $flagMap[$f['chat_type'].'_'.$f['chat_id']] = $f;
        foreach ($res as &$c) {
            $key = $c['type'] . '_' . ($c['type'] === 'group' ? $c['gid'] : $c['id']);
            $c['pinned'] = !empty($flagMap[$key]['pinned']);
            $c['muted']  = !empty($flagMap[$key]['muted']);
        }
        unset($c);
        $act = fn($c) => (int)($c['last_message_time'] ?? $c['friend_since'] ?? $c['joined_at'] ?? 0);
        usort($res, fn($a, $b) => (($b['pinned'] ? 1 : 0) <=> ($a['pinned'] ? 1 : 0))
            ?: ($act($b) <=> $act($a)));
        json_out($res);
    }


/* ──────────────── 群组 ──────────────── */
function api_create_group(int $uid): void {
    $b = body();
    $name = trim((string)($b['name'] ?? ''));
    if ($name === '') err_out('请填写群名称');
    $gid = gen_gid();
    $now = time();
    db()->prepare('INSERT INTO `groups`(group_id,name,owner_id,created_at) VALUES(?,?,?,?)')
        ->execute([$gid, $name, $uid, $now]);
    $rowId = (int)db()->lastInsertId();
    db()->prepare("INSERT INTO group_members(group_id,user_id,role,status,created_at) VALUES(?,?,'owner','active',?)")
        ->execute([$rowId, $uid, $now]);
    json_out(['ok' => true, 'group_id' => $gid, 'id' => $rowId, 'name' => $name]);
}

/* 群名片预览：用于 qr.php?gid=xxx 落地页在未入群的情况下也能看到群名 */
function api_peek_group(int $uid): void {
    $gid = trim((string)($_GET['group_id'] ?? ''));
    if ($gid === '') err_out('请输入群ID');
    $st = db()->prepare('SELECT id, group_id, name FROM `groups` WHERE group_id=? LIMIT 1');
    $st->execute([$gid]);
    $g = $st->fetch();
    if (!$g) err_out('群不存在', 404);
    $mem = group_member((int)$g['id'], $uid);
    json_out([
        'group_id'  => $g['group_id'],
        'name'      => $g['name'],
        'is_member' => ($mem && $mem['status'] === 'active'),
    ]);
}

function api_join_group(int $uid): void {
    $b = body();
    $gid = trim((string)($b['group_id'] ?? ''));
    if ($gid === '') err_out('请输入群ID');
    $st = db()->prepare('SELECT * FROM `groups` WHERE group_id=? LIMIT 1');
    $st->execute([$gid]);
    $g = $st->fetch();
    if (!$g) err_out('群不存在');

    $mem = group_member((int)$g['id'], $uid);
    if ($mem && $mem['status'] === 'active') err_out('你已在该群中');

    if ($mem) {
        db()->prepare(
            "UPDATE group_members
             SET status='active', role=IF(role='owner','owner',role)
             WHERE group_id=? AND user_id=?"
        )->execute([(int)$g['id'], $uid]);
    } else {
        db()->prepare(
            "INSERT INTO group_members(group_id,user_id,role,status,created_at) VALUES(?,?,'member','active',?)"
        )->execute([(int)$g['id'], $uid, time()]);
    }
    notify_users([$uid], 'c');
    json_out(['ok' => true, 'joined' => true, 'group_name' => $g['name']]);
}

function api_get_group(int $uid, int $gid): void {
    $st = db()->prepare('SELECT * FROM `groups` WHERE id=? LIMIT 1');
    $st->execute([$gid]);
    $g = $st->fetch();
    if (!$g) err_out('群不存在', 404);
    $me = group_member($gid, $uid);
    if (!$me || $me['status'] !== 'active') err_out('无权限', 403);

    $mem = db()->prepare(
        "SELECT u.id,u.username,u.account_id,u.gender,u.avatar,gm.role,gm.status
         FROM group_members gm JOIN users u ON u.id=gm.user_id
         WHERE gm.group_id=? AND gm.status='active'
         ORDER BY CASE gm.role WHEN 'owner' THEN 1 WHEN 'admin' THEN 2 ELSE 3 END, u.username"
    );
    $mem->execute([$gid]);
    json_out(array_merge($g, ['my_role' => $me['role'], 'members' => $mem->fetchAll()]));
}

function api_get_group_msgs(int $uid, int $gid): void {
    $me = group_member($gid, $uid);
    if (!$me || $me['status'] !== 'active') err_out('无权限', 403);
    $page = max(1, (int)($_GET['page'] ?? 1));
    $lim  = app_page_size();
    $off  = ($page - 1) * $lim;

    $st = db()->prepare(
        "SELECT m.id,m.group_id,m.sender_id,m.content,m.quote,m.edited_content,m.status,m.created_at,u.username AS sender_name
         FROM group_messages m JOIN users u ON u.id=m.sender_id
         WHERE m.group_id=? ORDER BY m.id DESC LIMIT " . ($lim + 1) . " OFFSET $off"
    );
    $st->execute([$gid]);
    $rows = $st->fetchAll();
    $more = count($rows) > $lim;      // 多取 1 条判断是否还有更多，不再 COUNT(*)
    if ($more) array_pop($rows);
    $lastEventId = ($page === 1) ? (int)db()->query("SELECT COALESCE(MAX(id),0) FROM msg_events")->fetchColumn() : 0;
    json_out(['messages' => array_reverse($rows), 'page' => $page, 'has_more' => $more, 'last_event_id' => $lastEventId]);
}


function api_poll_group_msgs(int $uid, int $gid): void {
    $me = group_member($gid, $uid);
    if (!$me || $me['status'] !== 'active') err_out('无权限', 403);
    $after = (int)($_GET['after'] ?? 0);
    $afterEvent = (int)($_GET['afterEvent'] ?? 0);

    $st = db()->prepare(
        "SELECT m.id,m.group_id,m.sender_id,m.content,m.quote,m.edited_content,m.status,m.created_at,u.username AS sender_name
         FROM group_messages m JOIN users u ON u.id=m.sender_id
         WHERE m.group_id=? AND m.id>? ORDER BY m.id ASC"
    );
    $st->execute([$gid, $after]);

    $ev = db()->prepare(
        "SELECT e.id,e.msg_id,e.event_type,e.new_content FROM msg_events e
         JOIN group_messages m ON m.id=e.msg_id
         WHERE e.table_name='group_messages' AND e.id>? AND m.group_id=? ORDER BY e.id ASC"
    );
    $ev->execute([$afterEvent, $gid]);
    json_out(['messages' => $st->fetchAll(), 'events' => $ev->fetchAll()]);
}

function api_send_group_msg(int $uid, int $gid): void {
    $b = body();
    $content = trim((string)($b['content'] ?? ''));
    if ($content === '') err_out('消息不能为空');
    $maxLen = site_setting_int('msg_max_len', 2000, 100, 20000);
    if (mb_strlen($content) > $maxLen) err_out('消息过长');
    $pdo = db();
    $ms = $pdo->prepare("SELECT gm.role, gm.status, u.username FROM group_members gm JOIN users u ON u.id=gm.user_id WHERE gm.group_id=? AND gm.user_id=? LIMIT 1");
    $ms->execute([$gid, $uid]);
    $me = $ms->fetch();
    if (!$me || $me['status'] !== 'active') err_out('无权限', 403);
    $quoteJson = build_quote_json('group', (int)($b['quote_msg_id'] ?? 0), $uid, $gid);
    $now = time();
    $pdo->prepare('INSERT INTO group_messages(group_id,sender_id,content,quote,created_at) VALUES(?,?,?,?,?)')
        ->execute([$gid, $uid, $content, $quoteJson, $now]);
    $id = (int)$pdo->lastInsertId();
    $row = [
        'id'             => $id,
        'group_id'       => $gid,
        'sender_id'      => $uid,
        'content'        => $content,
        'quote'          => $quoteJson,
        'edited_content' => null,
        'status'         => 'normal',
        'created_at'     => $now,
        'sender_name'    => $me['username'],
    ];
    json_out_then($row, function () use ($gid, $uid, $content, $me) {
        $ids = group_active_ids($gid);
        $gName = (string)(db()->query('SELECT name FROM `groups` WHERE id=' . $gid . ' LIMIT 1')->fetchColumn() ?: '群聊');
        $body = preg_match('/^\[img\].*\[\/img\]$/s', trim($content)) ? '[图片]' : mb_substr($content, 0, 60);
        $preview = $me['username'] . ': ' . $body;
        notify_users([$uid], 'c');
        $others = array_values(array_filter($ids, fn($x) => $x !== $uid));
        if ($others) {
            notify_users($others, 'c', [
                'title'     => $gName,
                'body'      => $preview,
                'sender_id' => $uid,
                'chat_type' => 'group',
                'chat_id'   => $gid,
            ]);
            foreach ($others as $rid) {
                $mt = db()->prepare("SELECT 1 FROM chat_flags WHERE user_id=? AND chat_type='group' AND chat_id=? AND muted=1 LIMIT 1");
                $mt->execute([$rid, $gid]);
                if (!$mt->fetchColumn()) {
                    trigger_mobile_push($rid, $gName, $preview, ['chat_type' => 'group', 'chat_id' => $gid]);
                }
            }
        }
    });
}


function api_recall_group_msg(int $uid, int $gid, int $msgId): void {
    $me = group_member($gid, $uid);
    if (!$me || $me['status'] !== 'active') err_out('无权限', 403);
    $st = db()->prepare('SELECT * FROM group_messages WHERE id=? AND group_id=? LIMIT 1');
    $st->execute([$msgId, $gid]);
    $msg = $st->fetch();
    if (!$msg) err_out('消息不存在', 404);
    if ((int)$msg['sender_id'] !== $uid) err_out('只能撤回自己的消息', 403);
    if ($msg['status'] === 'recalled') json_out(['ok' => true]);

    db()->prepare("UPDATE group_messages SET status='recalled' WHERE id=?")->execute([$msgId]);
    db()->prepare('INSERT INTO msg_events(table_name,msg_id,event_type,actor_id,created_at) VALUES(?,?,?,?,?)')
        ->execute(['group_messages', $msgId, 'recall', $uid, time()]);
    json_out_then(['ok' => true], function () use ($gid) {
        notify_users(group_active_ids($gid));
    });
}

function api_edit_group_msg(int $uid, int $gid, int $msgId): void {
    $b = body();
    $content = trim((string)($b['content'] ?? ''));
    if ($content === '') err_out('内容不能为空');
    $maxLen = site_setting_int('msg_max_len', 2000, 100, 20000);
    if (mb_strlen($content) > $maxLen) err_out('消息过长');
    $me = group_member($gid, $uid);
    if (!$me || $me['status'] !== 'active') err_out('无权限', 403);
    $st = db()->prepare('SELECT * FROM group_messages WHERE id=? AND group_id=? LIMIT 1');
    $st->execute([$msgId, $gid]);
    $msg = $st->fetch();
    if (!$msg) err_out('消息不存在', 404);
    if ((int)$msg['sender_id'] !== $uid) err_out('只能编辑自己的消息', 403);
    if ($msg['status'] === 'recalled') err_out('已撤回的消息不能编辑');
    if (preg_match('/^\[img\].*\[\/img\]$/s', trim((string)$msg['content']))) err_out('图片消息不能编辑');

    db()->prepare("UPDATE group_messages SET edited_content=?, status='edited' WHERE id=?")->execute([$content, $msgId]);
    db()->prepare('INSERT INTO msg_events(table_name,msg_id,event_type,new_content,actor_id,created_at) VALUES(?,?,?,?,?,?)')
        ->execute(['group_messages', $msgId, 'edit', $content, $uid, time()]);
    json_out_then(['ok' => true], function () use ($gid) {
        notify_users(group_active_ids($gid));
    });
}

function api_invite_group(int $uid, int $gid): void {
    $b = body();
    $userId = (int)($b['user_id'] ?? 0);
    if (!$userId) err_out('无效用户');
    $me = group_member($gid, $uid);
    if (!$me || $me['status'] !== 'active') err_out('无权限', 403);
    if (!are_friends($uid, $userId)) err_out('只能邀请好友');

    $already = group_member($gid, $userId);
    if ($already && $already['status'] === 'active')  err_out('该用户已在群中');
    if ($already && $already['status'] === 'invited') err_out('已发送邀请');

    $g = db()->prepare('SELECT name FROM `groups` WHERE id=? LIMIT 1');
    $g->execute([$gid]);
    $name = $g->fetchColumn();

    if ($already) {
        db()->prepare("UPDATE group_members SET status='invited',inviter_id=? WHERE group_id=? AND user_id=?")
            ->execute([$uid, $gid, $userId]);
    } else {
        db()->prepare("INSERT INTO group_members(group_id,user_id,role,status,inviter_id,created_at) VALUES(?,?,'member','invited',?,?)")
            ->execute([$gid, $userId, $uid, time()]);
    }
    notify_users([$userId], 'g');
    json_out(['ok' => true, 'group_name' => $name]);
}

function api_get_group_invites(int $uid): void {
    $st = db()->prepare(
        "SELECT gm.id AS mid,g.id AS gid,g.group_id,g.name AS group_name,u.username AS inviter_name,u.id AS inviter_id
         FROM group_members gm
         JOIN `groups` g ON g.id=gm.group_id
         JOIN users u ON u.id=gm.inviter_id
         WHERE gm.user_id=? AND gm.status='invited'"
    );
    $st->execute([$uid]);
    json_out($st->fetchAll());
}

function api_respond_invite(int $uid, int $gid): void {
    $b = body();
    $action = (string)($b['action'] ?? '');
    if (!in_array($action, ['accept', 'reject'], true)) err_out('无效操作');
    $me = group_member($gid, $uid);
    if (!$me || $me['status'] !== 'invited') err_out('无邀请记录', 404);
    if ($action === 'accept') {
        db()->prepare("UPDATE group_members SET status='active' WHERE group_id=? AND user_id=?")->execute([$gid, $uid]);
    } else {
        db()->prepare('DELETE FROM group_members WHERE group_id=? AND user_id=?')->execute([$gid, $uid]);
    }
    notify_users([$uid], 'cg');
    json_out(['ok' => true]);
}

function api_get_pending(int $uid, int $gid): void {
    $me = group_member($gid, $uid);
    if (!$me || !in_array($me['role'], ['owner', 'admin'], true)) err_out('无权限', 403);
    $st = db()->prepare(
        "SELECT gm.id AS mid,u.id AS user_id,u.username,u.account_id,u.gender,u.avatar
         FROM group_members gm JOIN users u ON u.id=gm.user_id
         WHERE gm.group_id=? AND gm.status='pending'"
    );
    $st->execute([$gid]);
    json_out($st->fetchAll());
}

function api_approve_member(int $uid, int $gid): void {
    $b = body();
    $userId = (int)($b['user_id'] ?? 0);
    $action = (string)($b['action'] ?? '');
    if (!in_array($action, ['accept', 'reject'], true)) err_out('无效操作');
    $me = group_member($gid, $uid);
    if (!$me || !in_array($me['role'], ['owner', 'admin'], true)) err_out('无权限', 403);
    if ($action === 'accept') {
        db()->prepare("UPDATE group_members SET status='active' WHERE group_id=? AND user_id=? AND status='pending'")
            ->execute([$gid, $userId]);
    } else {
        db()->prepare("DELETE FROM group_members WHERE group_id=? AND user_id=? AND status='pending'")
            ->execute([$gid, $userId]);
    }
    notify_users([$userId], 'cg');
    json_out(['ok' => true]);
}

function api_remove_member(int $uid, int $gid, int $tuid): void {
    $me = group_member($gid, $uid);
    if (!$me || !in_array($me['role'], ['owner', 'admin'], true)) err_out('无权限', 403);
    $target = group_member($gid, $tuid);
    if (!$target || $target['status'] !== 'active') err_out('用户不在群中', 404);
    if ($target['role'] === 'owner') err_out('不能移除群主');
    if ($me['role'] === 'admin' && $target['role'] === 'admin') err_out('管理员不能移除其他管理员');
    db()->prepare('DELETE FROM group_members WHERE group_id=? AND user_id=?')->execute([$gid, $tuid]);
    notify_users([$tuid], 'c');
    json_out(['ok' => true]);
}

function api_set_role(int $uid, int $gid): void {
    $b = body();
    $userId = (int)($b['user_id'] ?? 0);
    $role   = (string)($b['role'] ?? '');
    if (!in_array($role, ['admin', 'member', 'owner'], true)) err_out('无效角色');
    if ($userId === $uid) err_out('不能修改自己的角色');
    $me = group_member($gid, $uid);
    if (!$me || $me['role'] !== 'owner') err_out('只有群主可设置角色', 403);
    $target = group_member($gid, $userId);
    if (!$target || $target['status'] !== 'active') err_out('用户不在群中', 404);

    $pdo = db();
    if ($role === 'owner') {
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE group_members SET role='member' WHERE group_id=? AND user_id=?")->execute([$gid, $uid]);
            $pdo->prepare("UPDATE group_members SET role='owner' WHERE group_id=? AND user_id=?")->execute([$gid, $userId]);
            $pdo->prepare('UPDATE `groups` SET owner_id=? WHERE id=?')->execute([$userId, $gid]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    } else {
        $pdo->prepare('UPDATE group_members SET role=? WHERE group_id=? AND user_id=?')->execute([$role, $gid, $userId]);
    }
    json_out(['ok' => true]);
}

function api_leave_group(int $uid, int $gid): void {
    $me = group_member($gid, $uid);
    if (!$me || $me['status'] !== 'active') err_out('你不在该群', 404);
    if ($me['role'] === 'owner') err_out('群主需先转让群主再退群');
    db()->prepare('DELETE FROM group_members WHERE group_id=? AND user_id=?')->execute([$gid, $uid]);
    notify_users([$uid], 'c');
    json_out(['ok' => true]);
}

/* ──────────────── 图片代理 / 上传（cURL） ──────────────── */
function api_proxy_image(): void {
    $target = (string)($_GET['url'] ?? '');
    if ($target === '') err_out('缺少url参数', 400);
    $target = (string)preg_replace('#^http://#i', 'https://', $target);
    if (!proxy_is_allowed_url($target)) err_out('不允许的域名', 403);

    $origin = trim(site_setting('cors_origin', '*')) ?: '*';
    $etag = '"' . sha1($target) . '"';
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        header('ETag: ' . $etag);
        header('Cache-Control: public,max-age=604800,immutable');
        header('Access-Control-Allow-Origin: ' . $origin);
        http_response_code(304);
        exit;
    }

    $cacheDir = app_cache_dir();
    $cacheKey = sha1($target);
    $cacheBody = $cacheDir !== '' ? "$cacheDir/img/{$cacheKey}.bin" : '';
    $cacheMeta = $cacheDir !== '' ? "$cacheDir/img/{$cacheKey}.ct" : '';
    if ($cacheBody !== '' && is_file($cacheBody) && is_file($cacheMeta)) {
        $lct = trim((string)@file_get_contents($cacheMeta));
        if ($lct !== '') {
            header('Content-Type: ' . $lct);
            header('ETag: ' . $etag);
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: public,max-age=604800,immutable');
            header('Access-Control-Allow-Origin: ' . $origin);
            readfile($cacheBody);
            exit;
        }
    }

    $referer = trim(site_setting('proxy_referer', 'https://imgbb.com'));
    $headers = [
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
        'Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
    ];
    if ($referer !== '') $headers[] = 'Referer: ' . $referer;

    $data = false; $code = 0; $ct = ''; $msg = '';
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $url = $target;
        for ($hop = 0; $hop < 4; $hop++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_ENCODING       => '',
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_MAXFILESIZE    => 20 * 1024 * 1024,
            ]);
            $data = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $ct   = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            $loc  = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            if ($data === false) $msg = curl_error($ch);
            curl_close($ch);
            if ($data !== false && $code >= 300 && $code < 400 && $loc !== '') {
                if (!proxy_is_allowed_url($loc)) err_out('不允许的重定向目标', 403);
                $url = $loc;
                continue;
            }
            break;
        }
        if ($data !== false && $code >= 200 && $code < 300) break;
        if ($attempt === 0) usleep(300000);
    }
    if ($data === false) err_out('代理请求失败: ' . ($msg !== '' ? $msg : 'HTTP ' . $code), 502);
    if ($code < 200 || $code >= 300) err_out('代理请求失败: HTTP ' . $code, 502);
    $lct = strtolower(trim(explode(';', $ct)[0]));
    if (!in_array($lct, ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', 'image/bmp'], true)) {
        err_out('代理目标不是有效图片', 502);
    }
    if ($cacheBody !== '' && strlen($data) <= 512 * 1024) {
        $imgDir = "$cacheDir/img";
        if (!is_dir($imgDir)) @mkdir($imgDir, 0755, true);
        @file_put_contents($cacheBody, $data, LOCK_EX);
        @file_put_contents($cacheMeta, $lct, LOCK_EX);
    }
    header('Content-Type: ' . $lct);
    header('ETag: ' . $etag);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public,max-age=604800,immutable');
    header('Access-Control-Allow-Origin: ' . $origin);
    echo $data;
    exit;
}

function api_push_subscribe(int $uid): void {
    $b = body();
    $endpoint = (string)($b['endpoint'] ?? '');
    $p256dh   = (string)($b['keys']['p256dh'] ?? '');
    $auth     = (string)($b['keys']['auth'] ?? '');
    if ($endpoint === '') err_out('无效订阅');

    db_upsert(
        'push_subscriptions',
        [
            'user_id'    => $uid,
            'endpoint'   => $endpoint,
            'p256dh'     => $p256dh,
            'auth'       => $auth,
            'created_at' => time(),
        ],
        ['endpoint'],
        ['user_id', 'p256dh', 'auth']
    );
    json_out(['ok' => true]);
}

function api_fcm_register(int $uid): void {
    $b = body();
    $token = trim((string)($b['token'] ?? ''));
    $plat  = trim((string)($b['platform'] ?? 'android')) ?: 'android';
    if ($token === '' || strlen($token) > 500) err_out('无效 FCM 令牌');
    db_upsert('fcm_tokens', [
        'user_id'    => $uid,
        'token'      => $token,
        'platform'   => $plat,
        'updated_at' => time(),
    ], ['token'], ['user_id', 'platform', 'updated_at']);
    json_out(['ok' => true]);
}

function api_fcm_unregister(int $uid): void {
    $b = body();
    $token = trim((string)($b['token'] ?? ''));
    if ($token !== '') {
        db()->prepare('DELETE FROM fcm_tokens WHERE user_id=? AND token=?')->execute([$uid, $token]);
    }
    json_out(['ok' => true]);
}

function trigger_push_notification(int $senderId, int $receiverId, string $content): void {
    if (!site_setting_bool('push_enabled', true)) return;
    $vapidPublic  = trim(site_setting('vapid_public_key'));
    $vapidPrivate = trim(site_setting('vapid_private_key'));
    if ($vapidPublic === '' || $vapidPrivate === '') return;

    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoload)) return;

    $pdo = db();
    $mt = $pdo->prepare("SELECT 1 FROM chat_flags WHERE user_id=? AND chat_type='private' AND chat_id=? AND muted=1 LIMIT 1");
    $mt->execute([$receiverId, $senderId]);
    if ($mt->fetchColumn()) return;

    $st = $pdo->prepare('SELECT endpoint, p256dh, auth FROM push_subscriptions WHERE user_id=? LIMIT 5');
    $st->execute([$receiverId]);
    $subs = $st->fetchAll();
    if (!$subs) return;

    require_once $autoload;

    $s = $pdo->prepare('SELECT username FROM users WHERE id=? LIMIT 1');
    $s->execute([$senderId]);
    $senderName = (string)$s->fetchColumn();

    $pushBody = preg_match('/^\[img\].*\[\/img\]$/s', trim($content))
        ? '[图片]'
        : ($content !== '' ? mb_substr($content, 0, 60) : '你收到了一条消息');

    $brand = site_brand();
    $payload = json_encode([
        'title' => $senderName ?: '新消息',
        'body'  => $pushBody,
        'icon'  => $brand['logo'],
        'url'   => '/',
    ], JSON_UNESCAPED_UNICODE);

    try {
        $webPush = new \Minishlink\WebPush\WebPush([
            'VAPID' => [
                'subject'    => trim(site_setting('vapid_subject', 'mailto:admin@example.com')),
                'publicKey'  => $vapidPublic,
                'privateKey' => $vapidPrivate,
            ],
        ]);
        $del = $pdo->prepare('DELETE FROM push_subscriptions WHERE endpoint = ?');
        foreach ($subs as $sub) {
            $webPush->queueNotification(\Minishlink\WebPush\Subscription::create([
                'endpoint'  => $sub['endpoint'],
                'publicKey' => $sub['p256dh'],
                'authToken' => $sub['auth'],
            ]), $payload);
        }
        foreach ($webPush->flush() as $report) {
            if (!$report->isSuccess()) {
                $resp = $report->getResponse();
                if ($resp && in_array($resp->getStatusCode(), [404, 410], true)) {
                    $del->execute([(string)$report->getRequest()->getUri()]);
                }
            }
        }
    } catch (\Throwable $e) {
        error_log('inline push failed: ' . $e->getMessage());
    }
}

function api_upload_imgbb(int $uid): void {
    try {
        $res = handle_image_upload($_FILES['image'] ?? []);
        json_out($res);
    } catch (RuntimeException $e) {
        $code = (int)$e->getCode();
        err_out($e->getMessage(), ($code >= 400 && $code < 600) ? $code : 400);
    }
}

/* ──────────────── 会话置顶 / 消息免打扰（统一 flags 表） ──────────────── */

function api_toggle_chat_flag(int $uid): void {
    $b = body();
    $type = (string)($b['type'] ?? '');
    $cid  = (int)($b['id'] ?? 0);
    $flag = (string)($b['flag'] ?? '');
    if (!in_array($type, ['private', 'group'], true) || $cid <= 0 || !in_array($flag, ['pin', 'mute'], true)) err_out('参数错误');
    if ($type === 'private' && !are_friends($uid, $cid)) err_out('只能操作好友会话', 403);
    if ($type === 'group') {
        $m = group_member($cid, $uid);
        if (!$m || $m['status'] !== 'active') err_out('只能操作已加入的群聊', 403);
    }
    $col = $flag === 'pin' ? 'pinned' : 'muted';
    $st = db()->prepare('SELECT pinned, muted FROM chat_flags WHERE user_id=? AND chat_type=? AND chat_id=?');
    $st->execute([$uid, $type, $cid]);
    $row = $st->fetch();
    $newVal = $row ? (int)!((int)$row[$col]) : 1;
    db_upsert(
        'chat_flags',
        [
            'user_id'    => $uid,
            'chat_type'  => $type,
            'chat_id'    => $cid,
            $col         => $newVal,
            'created_at' => time(),
        ],
        ['user_id', 'chat_type', 'chat_id'],
        [$col => $newVal]
    );
    json_out(['ok' => true, 'flag' => $flag, 'value' => (bool)$newVal]);
}