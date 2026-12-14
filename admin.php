<?php
declare(strict_types=1);

/**
 * admin.php — 统一管理后台
 * 整合：数据概览 / 用户 / 朋友圈 / 群聊 / 私聊 / 群消息 / 好友 / 弹窗公告 / 全站设置 / 备份导出 / 管理员账号
 */

require __DIR__ . '/config.php';
require_once __DIR__ . '/includes/export.php';
ensure_schema();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function flash(?string $msg = null, string $type = 'ok'): string {
    if ($msg !== null) {
        $_SESSION['_flash'] = ['m' => $msg, 't' => $type];
        return '';
    }
    $f = $_SESSION['_flash'] ?? null;
    unset($_SESSION['_flash']);
    if (!$f) return '';
    $color = $f['t'] === 'err' ? '#DC2626' : '#059669';
    return '<div class="flash" style="background:' . $color . '">' . h($f['m']) . '</div>';
}

function is_admin(): bool { return !empty($_SESSION['_admin_ok']); }

function admin_guard(): void {
    if (!is_admin()) {
        header('Location: admin.php');
        exit;
    }
}

$brand = site_brand();

/* ──────────────── 登录 / 登出 ──────────────── */
if (($_POST['act'] ?? '') === 'login') {
    $ip = client_ip();
    $rlKey = 'admin_login|' . $ip;
    if (rl_count($rlKey, 900) >= 10) {
        flash('尝试次数过多，请 15 分钟后再试', 'err');
        header('Location: admin.php');
        exit;
    }
    $u = trim((string)($_POST['user'] ?? ''));
    $p = (string)($_POST['pass'] ?? '');
    if (verify_admin_login($u, $p)) {
        rl_clear($rlKey);
        session_regenerate_id(true);
        $_SESSION['_admin_ok'] = true;
        $_SESSION['_admin_user'] = $u;
        csrf_token();
        header('Location: admin.php');
        exit;
    }
    rl_add($rlKey, 900);
    flash('账号或密码错误', 'err');
    header('Location: admin.php');
    exit;
}

if (($_GET['act'] ?? '') === 'logout') {
    unset($_SESSION['_admin_ok'], $_SESSION['_admin_user'], $_SESSION['_csrf']);
    header('Location: admin.php');
    exit;
}

/* ──────────────── 已登录：导出下载（GET/POST） ──────────────── */
if (is_admin() && isset($_GET['export'])) {
    if (!csrf_verify((string)($_GET['csrf'] ?? ''))) {
        flash('安全校验失败，请刷新页面后重试', 'err');
        header('Location: admin.php?page=export');
        exit;
    }
    $exp = (string)$_GET['export'];
    try {
        switch ($exp) {
            case 'zip':
                export_download_zip(!empty($_GET['uploads']));
                break;
            case 'sql':
                export_download_sql();
                break;
            case 'sqlite':
                export_download_sqlite();
                break;
            case 'table':
                export_download_table((string)($_GET['table'] ?? ''), (string)($_GET['fmt'] ?? 'json'));
                break;
            case 'settings':
                export_download_settings(!empty($_GET['secrets']));
                break;
        }
    } catch (Throwable $e) {
        flash('导出失败: ' . $e->getMessage(), 'err');
        header('Location: admin.php?page=export');
        exit;
    }
}

/* ──────────────── 已登录：管理操作（全部 POST + CSRF） ──────────────── */
if (is_admin() && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    admin_guard();
    if (!csrf_verify((string)($_POST['csrf'] ?? ''))) {
        flash('安全令牌失效，请重试', 'err');
        header('Location: admin.php');
        exit;
    }
    $act  = (string)($_POST['act'] ?? '');
    $id   = (int)($_POST['id'] ?? 0);
    $back = 'admin.php?page=' . urlencode((string)($_POST['back'] ?? 'dashboard'));
    if (!empty($_POST['tab'])) {
        $back .= '&tab=' . urlencode((string)$_POST['tab']);
    }

    try {
        switch ($act) {
            case 'user_del':
                $pdo = db();
                $pdo->beginTransaction();
                foreach (['messages', 'group_messages', 'moments', 'moment_likes', 'moment_comments',
                          'moment_visibilities', 'moment_privacy', 'ai_messages', 'push_subscriptions', 'announcement_views'] as $t) {
                    try {
                        $c = ($t === 'group_messages' || $t === 'messages') ? 'sender_id' : 'user_id';
                        $pdo->prepare("DELETE FROM `$t` WHERE `$c`=?")->execute([$id]);
                    } catch (Throwable $e) {}
                }
                try { $pdo->prepare('DELETE FROM messages WHERE receiver_id=?')->execute([$id]); } catch (Throwable $e) {}
                $pdo->prepare('DELETE FROM group_members WHERE user_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM friendships WHERE requester_id=? OR addressee_id=?')->execute([$id, $id]);
                $pdo->prepare('DELETE FROM blocked_users WHERE user_id=? OR blocked_id=?')->execute([$id, $id]);
                $pdo->prepare('DELETE FROM chat_flags WHERE user_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
                $pdo->commit();
                flash('用户 #' . $id . ' 及其全部数据已删除');
                break;

            case 'user_reset':
                $np = (string)($_POST['newpass'] ?? '');
                if (strlen($np) < 6) { flash('新密码至少 6 位', 'err'); break; }
                db()->prepare('UPDATE users SET password_hash=? WHERE id=?')
                    ->execute([password_hash($np, PASSWORD_DEFAULT), $id]);
                flash('用户 #' . $id . ' 密码已重置');
                break;

            case 'user_edit':
                $un  = trim((string)($_POST['username'] ?? ''));
                $em  = strtolower(trim((string)($_POST['email'] ?? '')));
                $aid = strtolower(trim((string)($_POST['account_id'] ?? '')));
                if ($un === '' || !filter_var($em, FILTER_VALIDATE_EMAIL) || $aid === '') {
                    flash('资料格式不正确', 'err');
                    break;
                }
                $st = db()->prepare('SELECT 1 FROM users WHERE account_id=? AND id<>? LIMIT 1');
                $st->execute([$aid, $id]);
                if ($st->fetchColumn()) { flash('账号ID已被占用', 'err'); break; }
                db()->prepare('UPDATE users SET username=?, email=?, account_id=? WHERE id=?')
                    ->execute([$un, $em, $aid, $id]);
                flash('用户 #' . $id . ' 资料已更新');
                break;

            case 'moment_del':
                $pdo = db();
                $pdo->prepare('DELETE FROM moments WHERE id=?')->execute([$id]);
                foreach (['moment_likes', 'moment_comments', 'moment_visibilities'] as $t) {
                    $pdo->prepare("DELETE FROM `$t` WHERE moment_id=?")->execute([$id]);
                }
                flash('动态 #' . $id . ' 已删除');
                break;

            case 'group_del':
                $pdo = db();
                $pdo->prepare('DELETE FROM `groups` WHERE id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM group_members WHERE group_id=?')->execute([$id]);
                $pdo->prepare('DELETE FROM group_messages WHERE group_id=?')->execute([$id]);
                flash('群 #' . $id . ' 已解散');
                break;

            case 'gmember_del':
                $gid = (int)($_POST['gid'] ?? 0);
                db()->prepare('DELETE FROM group_members WHERE group_id=? AND user_id=?')->execute([$gid, $id]);
                flash('成员已移出群 #' . $gid);
                break;

            case 'msg_del':
                db()->prepare('DELETE FROM messages WHERE id=?')->execute([$id]);
                flash('消息 #' . $id . ' 已删除');
                break;

            case 'gmsg_del':
                db()->prepare('DELETE FROM group_messages WHERE id=?')->execute([$id]);
                flash('群消息 #' . $id . ' 已删除');
                break;

            case 'friend_del':
                $a = (int)($_POST['uid_a'] ?? 0);
                $b = (int)($_POST['uid_b'] ?? 0);
                db()->prepare('DELETE FROM friendships WHERE (requester_id=? AND addressee_id=?) OR (requester_id=? AND addressee_id=?)')
                    ->execute([$a, $b, $b, $a]);
                flash('好友关系已删除');
                break;

            /* ── 弹窗公告管理（原 notice_admin.php 完整整合） ── */
            case 'notice_save':
                $title        = trim((string)($_POST['title'] ?? ''));
                $content      = trim((string)($_POST['content'] ?? ''));
                $type         = (string)($_POST['type'] ?? 'info');
                $allowDismiss = !empty($_POST['allow_dismiss']) ? 1 : 0;
                $duration     = trim((string)($_POST['duration'] ?? 'forever'));
                $showMode     = (string)($_POST['show_mode'] ?? 'count');
                $showCount    = max(1, (int)($_POST['show_count'] ?? 1));
                $sortOrder    = (int)($_POST['sort_order'] ?? 0);
                if (!in_array($type, ['info', 'notice', 'warning', 'success'], true)) $type = 'info';
                if (!in_array($showMode, ['count', 'always'], true)) $showMode = 'count';
                if ($content === '') { flash('公告内容不能为空', 'err'); break; }
                $endAt = 0;
                if ($duration !== '' && $duration !== 'forever') {
                    $days = (int)$duration;
                    if ($days > 0) $endAt = time() + $days * 86400;
                }
                if ($id > 0) {
                    db()->prepare('UPDATE announcements SET title=?, content=?, type=?, allow_dismiss=?, end_at=?, show_mode=?, show_count=?, sort_order=? WHERE id=?')
                        ->execute([$title, $content, $type, $allowDismiss, $endAt, $showMode, $showCount, $sortOrder, $id]);
                    flash('公告 #' . $id . ' 已更新');
                } else {
                    db()->prepare("INSERT INTO announcements (title, content, type, allow_dismiss, end_at, show_mode, show_count, sort_order, created_at, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')")
                        ->execute([$title, $content, $type, $allowDismiss, $endAt, $showMode, $showCount, $sortOrder, time()]);
                    flash('新公告已发布');
                }
                break;

            case 'notice_archive':
                db()->prepare("UPDATE announcements SET status='archived', archived_at=? WHERE id=?")->execute([time(), $id]);
                flash('公告 #' . $id . ' 已归档');
                break;

            case 'notice_restore':
                db()->prepare("UPDATE announcements SET status='active', archived_at=0 WHERE id=?")->execute([$id]);
                flash('公告 #' . $id . ' 已恢复展示');
                break;

            case 'notice_purge':
                db()->prepare('DELETE FROM announcement_views WHERE ann_id=?')->execute([$id]);
                db()->prepare('DELETE FROM announcements WHERE id=?')->execute([$id]);
                flash('公告 #' . $id . ' 已永久删除');
                break;

            /* ── 全站设置保存 ── */
            case 'save_settings':
                $kv = [];
                $allowedKeys = (array)($_POST['keys'] ?? []);
                foreach ($allowedKeys as $k) {
                    $k = (string)$k;
                    if (!array_key_exists($k, SITE_SETTING_DEFAULTS)) continue;
                    $kv[$k] = (string)($_POST['s'][$k] ?? '');
                }
                // 处理直接上传的 Logo / Favicon 文件
                if (!empty($_FILES['upload_logo']['tmp_name']) && ($_FILES['upload_logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    $kv['site_logo'] = upload_site_brand_asset($_FILES['upload_logo'], 'logo');
                }
                if (!empty($_FILES['upload_favicon']['tmp_name']) && ($_FILES['upload_favicon']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    $kv['site_favicon'] = upload_site_brand_asset($_FILES['upload_favicon'], 'favicon');
                }
                site_save_settings($kv);
                flash('设置已保存并立即生效');
                break;

            case 'gen_vapid':
                $keys = generate_vapid_keys();
                if (!$keys || empty($keys['publicKey']) || empty($keys['privateKey'])) {
                    flash('生成失败：请确认已安装 vendor/minishlink/web-push 且启用了 OpenSSL 扩展', 'err');
                } else {
                    site_save_settings([
                        'vapid_public_key'  => (string)$keys['publicKey'],
                        'vapid_private_key' => (string)$keys['privateKey'],
                    ]);
                    flash('已重新生成 VAPID 推送密钥对（已保存）');
                }
                break;

            case 'import_settings':
                if (empty($_FILES['settings_file']['tmp_name']) || ($_FILES['settings_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    flash('请选择要导入的设置 JSON 文件', 'err');
                    break;
                }
                $raw = (string)@file_get_contents((string)$_FILES['settings_file']['tmp_name']);
                $n = import_settings_from_json($raw);
                flash("已成功导入 {$n} 项站点设置");
                break;

            /* ── 修改管理员账号密码 ── */
            case 'change_admin_pwd':
                $oldU = trim((string)($_POST['old_user'] ?? ''));
                $oldP = (string)($_POST['old_pass'] ?? '');
                $newU = trim((string)($_POST['new_user'] ?? ''));
                $newP = (string)($_POST['new_pass'] ?? '');
                $cfmP = (string)($_POST['confirm_pass'] ?? '');
                if (!verify_admin_login($oldU, $oldP)) { flash('当前管理员账号或密码错误', 'err'); break; }
                if ($newU === '' || mb_strlen($newU) > 64) { flash('新用户名格式不正确', 'err'); break; }
                if (strlen($newP) < 6 || strlen($newP) > 128) { flash('新密码长度需为 6~128 位', 'err'); break; }
                if ($newP !== $cfmP) { flash('两次输入的新密码不一致', 'err'); break; }
                set_admin_credentials($newU, $newP);
                $_SESSION['_admin_user'] = $newU;
                flash('管理员账号密码已更新');
                break;
        }
    } catch (Throwable $e) {
        flash('操作失败: ' . $e->getMessage(), 'err');
    }
    header('Location: ' . $back);
    exit;
}

/* ──────────────── 未登录：登录页 ──────────────── */
if (!is_admin()) {
    $err = flash();
    ?><!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <link rel="icon" href="<?= h($brand['favicon']) ?>">
    <title>后台登录 - <?= h($brand['name']) ?></title><style>
    *{box-sizing:border-box;margin:0;padding:0}
    body{min-height:100vh;display:flex;align-items:center;justify-content:center;
      background:linear-gradient(135deg,#0A1628,#0E2440);font-family:'PingFang SC','Microsoft YaHei',system-ui,sans-serif;padding:16px}
    .card{background:rgba(255,255,255,.97);border-radius:18px;padding:34px 30px;width:min(380px,100%);box-shadow:0 24px 80px rgba(0,0,0,.45)}
    .hd{display:flex;align-items:center;gap:12px;margin-bottom:18px}
    .hd img{width:44px;height:44px;border-radius:12px;object-fit:cover}
    h1{font-size:20px;color:#0A0D14}
    .sub{font-size:12px;color:#6B7280;margin-top:2px}
    label{display:block;font-size:11px;font-weight:700;color:#6B7280;margin:12px 0 5px;text-transform:uppercase;letter-spacing:.6px}
    input{width:100%;height:44px;border:1.5px solid #EAECEF;border-radius:10px;padding:0 12px;font-size:14px;outline:none;background:#FAFAFA}
    input:focus{border-color:#07C160;background:#fff}
    button{width:100%;height:45px;margin-top:20px;background:linear-gradient(135deg,#07C160,#06AD56);color:#fff;border:none;
      border-radius:11px;font-size:15px;font-weight:700;cursor:pointer}
    .flash{color:#fff;font-size:13px;border-radius:9px;padding:9px 12px;margin-bottom:12px;text-align:center}
    </style></head><body><div class="card">
    <div class="hd">
      <img src="<?= h($brand['logo']) ?>" alt="" onerror="this.style.display='none'">
      <div><h1><?= h($brand['name']) ?> 管理后台</h1><div class="sub">请输入管理员账号登录</div></div>
    </div>
    <?= $err ?>
    <form method="post">
      <input type="hidden" name="act" value="login">
      <label>账号</label><input name="user" autocomplete="username" required>
      <label>密码</label><input name="pass" type="password" autocomplete="current-password" required>
      <button>登 录</button>
    </form></div></body></html><?php
    exit;
}

/* ──────────────── 已登录：渲染后台页面 ──────────────── */
admin_guard();
$pdo  = db();
$csrf = csrf_token();
$page = (string)($_GET['page'] ?? 'dashboard');
$tab  = (string)($_GET['tab'] ?? 'brand');
$q    = trim((string)($_GET['q'] ?? ''));
$pg   = max(1, (int)($_GET['pg'] ?? 1));
$PER  = 20;
$off  = ($pg - 1) * $PER;

$cnt = fn(string $sql, array $p = []): int => (function () use ($pdo, $sql, $p) {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return (int)$st->fetchColumn();
})();

function pager(int $total, int $per, int $pg, string $page, string $q): void {
    $pages = (int)ceil($total / $per);
    if ($pages <= 1) return;
    echo '<div class="pager">';
    for ($i = 1; $i <= $pages; $i++) {
        if ($pages > 9 && abs($i - $pg) > 3 && $i !== 1 && $i !== $pages) {
            if ($i === 2 || $i === $pages - 1) echo '<span>…</span>';
            continue;
        }
        $cls = $i === $pg ? 'on' : '';
        echo '<a class="' . $cls . '" href="admin.php?page=' . h($page) . '&pg=' . $i . '&q=' . urlencode($q) . '">' . $i . '</a>';
    }
    echo '</div>';
}

$S = site_settings_all(true);
$csrfInput = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';

ob_start();

if ($page === 'dashboard') {
    $todayUsers = $cnt('SELECT COUNT(*) FROM users WHERE created_at>=?', [strtotime('today')]);
    $stats = [
        ['👥', '注册用户', $cnt('SELECT COUNT(*) FROM users')],
        ['🆕', '今日新增', $todayUsers],
        ['🌐', '朋友圈动态', $cnt('SELECT COUNT(*) FROM moments')],
        ['💬', '私聊消息', $cnt('SELECT COUNT(*) FROM messages')],
        ['🏘️', '群聊数量', $cnt('SELECT COUNT(*) FROM `groups`')],
        ['📨', '群消息', $cnt('SELECT COUNT(*) FROM group_messages')],
        ['🤝', '好友关系', $cnt("SELECT COUNT(*) FROM friendships WHERE status='accepted'")],
        ['📢', '活跃公告', $cnt("SELECT COUNT(*) FROM announcements WHERE status='active'")],
    ];
    echo '<div class="grid">';
    foreach ($stats as $s) {
        echo '<div class="stat"><div class="si">' . $s[0] . '</div><div><div class="sv">' . number_format($s[2]) . '</div><div class="sl">' . $s[1] . '</div></div></div>';
    }
    echo '</div>';

    $dbInfo = db_is_sqlite()
        ? 'SQLite（' . h(db_sqlite_path()) . ' · ' . (is_file(db_sqlite_path()) ? round(filesize(db_sqlite_path()) / 1024, 1) . ' KB' : '0 KB') . '）'
        : 'MySQL（' . h((string)(app_config()['db_host'] ?? '')) . '/' . h((string)(app_config()['db_name'] ?? '')) . '）';
    $upDrv = site_setting('upload_driver', 'local');
    $upLabel = ['local' => '本地存储', 'imgbb' => 'ImgBB 图床', 'custom' => '自定义图床 API'][$upDrv] ?? $upDrv;
    echo '<div class="card2" style="margin-top:16px"><div class="row1"><b>🖥️ 运行环境</b><span class="dim">PHP ' . h(PHP_VERSION) . ' · 数据库：' . $dbInfo . ' · 图床：' . h($upLabel) . '</span></div></div>';

    if (db_is_sqlite()) {
        $realDb = realpath(dirname(db_sqlite_path())) ?: '';
        $realWeb = realpath(__DIR__) ?: '';
        if ($realDb !== '' && $realWeb !== '' && str_starts_with($realDb, $realWeb)) {
            echo '<div class="warn">⚠️ 当前 SQLite 文件位于 Web 公开目录内：若使用 Nginx 请确保已配置 <code>location ^~ /data/ { deny all; }</code>，或将数据库移至上级私有目录。</div>';
        }
    }

    echo '<h2 class="sec">最新注册用户</h2><div class="tbl-wrap"><table><tr><th>ID</th><th>账号ID</th><th>用户名</th><th>邮箱</th><th>注册时间</th></tr>';
    $st = $pdo->query('SELECT id,account_id,username,email,created_at FROM users ORDER BY id DESC LIMIT 8');
    foreach ($st->fetchAll() as $r) {
        echo '<tr><td>' . $r['id'] . '</td><td>' . h($r['account_id']) . '</td><td>' . h($r['username']) . '</td><td>' . h($r['email']) . '</td><td>' . date('Y-m-d H:i', (int)$r['created_at']) . '</td></tr>';
    }
    echo '</table></div>';
}

elseif ($page === 'users') {
    $where = ''; $p = [];
    if ($q !== '') {
        $where = 'WHERE account_id LIKE ? OR username LIKE ? OR email LIKE ? OR id=?';
        $like = "%$q%";
        $p = [$like, $like, $like, (int)$q];
    }
    $total = $cnt("SELECT COUNT(*) FROM users $where", $p);
    $st = $pdo->prepare("SELECT * FROM users $where ORDER BY id DESC LIMIT $PER OFFSET $off");
    $st->execute($p);
    echo '<h2 class="sec">用户管理（共 ' . $total . ' 人）</h2>';
    foreach ($st->fetchAll() as $r) {
        echo '<div class="card2"><div class="row1"><b>#' . $r['id'] . ' ' . h($r['username']) . '</b>'
           . '<span class="dim">@' . h($r['account_id']) . ' · ' . h($r['email']) . ' · ' . date('Y-m-d', (int)$r['created_at']) . '</span></div>'
           . '<details><summary>编辑 / 重置密码 / 删除</summary>'
           . '<form method="post" class="inline">' . $csrfInput . '<input type="hidden" name="act" value="user_edit"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="back" value="users">'
           . '<label>用户名</label><input name="username" value="' . h($r['username']) . '">'
           . '<label>邮箱</label><input name="email" value="' . h($r['email']) . '">'
           . '<label>账号ID</label><input name="account_id" value="' . h($r['account_id']) . '">'
           . '<button class="b ok">保存资料</button></form>'
           . '<form method="post" class="inline" onsubmit="return confirm(\'确定重置该用户密码？\')">' . $csrfInput . '<input type="hidden" name="act" value="user_reset"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="back" value="users">'
           . '<label>重置密码（至少6位）</label><input name="newpass" required><button class="b">重置密码</button></form>'
           . '<form method="post" onsubmit="return confirm(\'⚠️ 将删除该用户及其所有数据，确定？\')">' . $csrfInput . '<input type="hidden" name="act" value="user_del"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="back" value="users"><button class="b danger">永久删除该用户</button></form>'
           . '</details></div>';
    }
    pager($total, $PER, $pg, 'users', $q);
}

elseif ($page === 'moments') {
    $total = $cnt('SELECT COUNT(*) FROM moments');
    $st = $pdo->prepare("SELECT m.*, u.username FROM moments m JOIN users u ON u.id=m.user_id ORDER BY m.id DESC LIMIT $PER OFFSET $off");
    $st->execute();
    echo '<h2 class="sec">朋友圈动态（共 ' . $total . ' 条）</h2><div class="tbl-wrap"><table><tr><th>ID</th><th>作者</th><th>内容</th><th>可见</th><th>时间</th><th>操作</th></tr>';
    foreach ($st->fetchAll() as $r) {
        $imgs = $r['images'] ? count((array)json_decode((string)$r['images'], true)) : 0;
        $c = mb_substr(trim((string)$r['content']), 0, 60);
        echo '<tr><td>' . $r['id'] . '</td><td>' . h($r['username']) . '</td><td>' . h($c) . ($imgs ? " [$imgs图]" : '') . '</td><td>' . h($r['visibility']) . '</td><td>' . date('m-d H:i', (int)$r['created_at']) . '</td>'
           . '<td><form method="post" onsubmit="return confirm(\'删除该动态？\')">' . $csrfInput . '<input type="hidden" name="act" value="moment_del"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="back" value="moments"><button class="b danger sm">删除</button></form></td></tr>';
    }
    echo '</table></div>';
    pager($total, $PER, $pg, 'moments', $q);
}

elseif ($page === 'groups') {
    $total = $cnt('SELECT COUNT(*) FROM `groups`');
    $st = $pdo->prepare("SELECT g.*, (SELECT COUNT(*) FROM group_members gm WHERE gm.group_id=g.id AND gm.status='active') AS mem FROM `groups` g ORDER BY g.id DESC LIMIT $PER OFFSET $off");
    $st->execute();
    echo '<h2 class="sec">群聊管理（共 ' . $total . ' 个）</h2>';
    foreach ($st->fetchAll() as $r) {
        echo '<div class="card2"><div class="row1"><b>' . h($r['name']) . '</b><span class="dim">群ID ' . h($r['group_id']) . ' · ' . $r['mem'] . ' 名成员 · 群主 #' . $r['owner_id'] . '</span>'
           . '<form method="post" style="margin-left:auto" onsubmit="return confirm(\'解散该群？所有群消息将被删除\')">' . $csrfInput . '<input type="hidden" name="act" value="group_del"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="back" value="groups"><button class="b danger sm">解散</button></form></div>'
           . '<details><summary>查看成员</summary><table>';
        $ms = $pdo->prepare('SELECT gm.user_id,gm.role,gm.status,u.username FROM group_members gm JOIN users u ON u.id=gm.user_id WHERE gm.group_id=? ORDER BY gm.status,gm.role');
        $ms->execute([$r['id']]);
        foreach ($ms->fetchAll() as $m) {
            echo '<tr><td>#' . $m['user_id'] . ' ' . h($m['username']) . '</td><td>' . h($m['role']) . ' / ' . h($m['status']) . '</td><td><form method="post" onsubmit="return confirm(\'移出该成员？\')">' . $csrfInput . '<input type="hidden" name="act" value="gmember_del"><input type="hidden" name="gid" value="' . $r['id'] . '"><input type="hidden" name="id" value="' . $m['user_id'] . '"><input type="hidden" name="back" value="groups"><button class="b danger sm">移出</button></form></td></tr>';
        }
        echo '</table></details></div>';
    }
    pager($total, $PER, $pg, 'groups', $q);
}

elseif ($page === 'msgs') {
    $total = $cnt('SELECT COUNT(*) FROM messages');
    $st = $pdo->prepare("SELECT m.*, s.username sn, r.username rn FROM messages m JOIN users s ON s.id=m.sender_id JOIN users r ON r.id=m.receiver_id ORDER BY m.id DESC LIMIT $PER OFFSET $off");
    $st->execute();
    echo '<h2 class="sec">私聊消息（共 ' . $total . ' 条）</h2><div class="tbl-wrap"><table><tr><th>ID</th><th>发送 → 接收</th><th>内容</th><th>状态</th><th>时间</th><th>操作</th></tr>';
    foreach ($st->fetchAll() as $r) {
        $c = mb_substr((string)$r['content'], 0, 50);
        echo '<tr><td>' . $r['id'] . '</td><td>#' . $r['sender_id'] . ' ' . h($r['sn']) . ' → #' . $r['receiver_id'] . ' ' . h($r['rn']) . '</td><td>' . h($c) . '</td><td>' . h($r['status']) . '</td><td>' . date('m-d H:i', (int)$r['created_at']) . '</td>'
           . '<td><form method="post" onsubmit="return confirm(\'删除该消息？\')">' . $csrfInput . '<input type="hidden" name="act" value="msg_del"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="back" value="msgs"><button class="b danger sm">删除</button></form></td></tr>';
    }
    echo '</table></div>';
    pager($total, $PER, $pg, 'msgs', $q);
}

elseif ($page === 'gmsgs') {
    $total = $cnt('SELECT COUNT(*) FROM group_messages');
    $st = $pdo->prepare("SELECT m.*, u.username sn, g.name gname FROM group_messages m JOIN users u ON u.id=m.sender_id JOIN `groups` g ON g.id=m.group_id ORDER BY m.id DESC LIMIT $PER OFFSET $off");
    $st->execute();
    echo '<h2 class="sec">群消息（共 ' . $total . ' 条）</h2><div class="tbl-wrap"><table><tr><th>ID</th><th>群 / 发送者</th><th>内容</th><th>状态</th><th>时间</th><th>操作</th></tr>';
    foreach ($st->fetchAll() as $r) {
        $c = mb_substr((string)$r['content'], 0, 50);
        echo '<tr><td>' . $r['id'] . '</td><td>' . h($r['gname']) . ' / ' . h($r['sn']) . '</td><td>' . h($c) . '</td><td>' . h($r['status']) . '</td><td>' . date('m-d H:i', (int)$r['created_at']) . '</td>'
           . '<td><form method="post" onsubmit="return confirm(\'删除该群消息？\')">' . $csrfInput . '<input type="hidden" name="act" value="gmsg_del"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="back" value="gmsgs"><button class="b danger sm">删除</button></form></td></tr>';
    }
    echo '</table></div>';
    pager($total, $PER, $pg, 'gmsgs', $q);
}

elseif ($page === 'friends') {
    $total = $cnt("SELECT COUNT(*) FROM friendships WHERE status='accepted'");
    $st = $pdo->prepare("SELECT f.*, a.username ua, b.username ub FROM friendships f JOIN users a ON a.id=f.requester_id JOIN users b ON b.id=f.addressee_id WHERE f.status='accepted' ORDER BY f.id DESC LIMIT $PER OFFSET $off");
    $st->execute();
    echo '<h2 class="sec">好友关系（共 ' . $total . ' 对）</h2><div class="tbl-wrap"><table><tr><th>双方</th><th>备注</th><th>建立时间</th><th>操作</th></tr>';
    foreach ($st->fetchAll() as $r) {
        echo '<tr><td>#' . $r['requester_id'] . ' ' . h($r['ua']) . ' ⇄ #' . $r['addressee_id'] . ' ' . h($r['ub']) . '</td><td>' . h($r['remark'] ?? '') . ' / ' . h($r['remark_rev'] ?? '') . '</td><td>' . date('Y-m-d', (int)$r['created_at']) . '</td>'
           . '<td><form method="post" onsubmit="return confirm(\'解除该好友关系？\')">' . $csrfInput . '<input type="hidden" name="act" value="friend_del"><input type="hidden" name="uid_a" value="' . $r['requester_id'] . '"><input type="hidden" name="uid_b" value="' . $r['addressee_id'] . '"><input type="hidden" name="back" value="friends"><button class="b danger sm">解除</button></form></td></tr>';
    }
    echo '</table></div>';
    pager($total, $PER, $pg, 'friends', $q);
}

elseif ($page === 'notices') {
    $editId = (int)($_GET['edit'] ?? 0);
    $editing = null;
    if ($editId > 0) {
        $es = $pdo->prepare('SELECT * FROM announcements WHERE id=? LIMIT 1');
        $es->execute([$editId]);
        $editing = $es->fetch() ?: null;
    }
    $nStatus = ($_GET['st'] ?? 'active') === 'archived' ? 'archived' : 'active';
    $st = $pdo->prepare("
        SELECT a.*, COALESCE(vs.total_views, 0) AS total_views, COALESCE(vs.total_users, 0) AS total_users
        FROM announcements a
        LEFT JOIN (
            SELECT ann_id, SUM(view_count) AS total_views, COUNT(DISTINCT user_id) AS total_users
            FROM announcement_views GROUP BY ann_id
        ) vs ON vs.ann_id = a.id
        WHERE a.status = ?
        ORDER BY a.sort_order DESC, a.id DESC
    ");
    $st->execute([$nStatus]);
    $rows = $st->fetchAll();

    $eTitle = $editing ? (string)$editing['title'] : '';
    $eCont  = $editing ? (string)$editing['content'] : '';
    $eType  = $editing ? (string)$editing['type'] : 'info';
    $eDis   = $editing ? (int)$editing['allow_dismiss'] : 1;
    $eMode  = $editing ? (string)$editing['show_mode'] : 'count';
    $eCnt   = $editing ? (int)$editing['show_count'] : 1;
    $eSort  = $editing ? (int)$editing['sort_order'] : 0;
    $eDur   = 'forever';
    if ($editing && (int)$editing['end_at'] > time()) {
        $eDur = (string)max(1, (int)ceil(((int)$editing['end_at'] - time()) / 86400));
    }

    echo '<div class="card2"><h2 class="sec" style="margin-top:0">' . ($editing ? '✏️ 编辑公告 #' . $editing['id'] : '➕ 发布新弹窗公告') . '</h2>';
    echo '<form method="post">' . $csrfInput . '<input type="hidden" name="act" value="notice_save"><input type="hidden" name="id" value="' . ($editing ? (int)$editing['id'] : 0) . '"><input type="hidden" name="back" value="notices">';
    echo '<div class="form-grid">';
    echo '<div><label>公告标题</label><input name="title" value="' . h($eTitle) . '" placeholder="例如：系统更新通知"></div>';
    echo '<div><label>样式类型</label><select name="type">';
    foreach (['info' => '📢 普通通知', 'notice' => '⚠️ 重要提醒', 'warning' => '❗ 警告弹窗', 'success' => '✅ 好消息'] as $k => $lbl) {
        echo '<option value="' . $k . '"' . ($eType === $k ? ' selected' : '') . '>' . $lbl . '</option>';
    }
    echo '</select></div>';
    echo '<div><label>展示策略</label><select name="show_mode">'
       . '<option value="count"' . ($eMode === 'count' ? ' selected' : '') . '>按次数限制展示</option>'
       . '<option value="always"' . ($eMode === 'always' ? ' selected' : '') . '>每次打开都展示</option></select></div>';
    echo '<div><label>展示次数（限次模式生效）</label><input type="number" min="1" name="show_count" value="' . $eCnt . '"></div>';
    echo '<div><label>有效时长（forever 或天数，如 7）</label><input name="duration" value="' . h($eDur) . '" placeholder="forever 或天数"></div>';
    echo '<div><label>排序权重（越大越靠前）</label><input type="number" name="sort_order" value="' . $eSort . '"></div>';
    echo '</div>';
    echo '<label>公告正文 *</label><textarea name="content" rows="4" required placeholder="支持换行显示">' . h($eCont) . '</textarea>';
    echo '<label class="chk"><input type="checkbox" name="allow_dismiss" value="1"' . ($eDis ? ' checked' : '') . '> 允许用户点击「不再提示」</label>';
    echo '<div style="display:flex;gap:10px;margin-top:10px"><button class="b ok">' . ($editing ? '保存修改' : '发布公告') . '</button>';
    if ($editing) echo '<a class="b" href="admin.php?page=notices" style="text-decoration:none">取消编辑</a>';
    echo '</div></form></div>';

    echo '<div class="subtabs"><a class="' . ($nStatus === 'active' ? 'on' : '') . '" href="admin.php?page=notices&st=active">📢 展示中</a>'
       . '<a class="' . ($nStatus === 'archived' ? 'on' : '') . '" href="admin.php?page=notices&st=archived">🗄️ 已归档</a></div>';

    if (!$rows) {
        echo '<div class="card2 dim">暂无公告记录</div>';
    } else {
        foreach ($rows as $r) {
            $endStr = (int)$r['end_at'] > 0 ? date('Y-m-d H:i', (int)$r['end_at']) : '永久';
            echo '<div class="card2"><div class="row1"><b>#' . $r['id'] . ' ' . h($r['title'] ?: '（无标题）') . '</b>'
               . '<span class="pill">' . h($r['type']) . '</span>'
               . '<span class="dim">触达 ' . (int)$r['total_users'] . ' 人 / 展示 ' . (int)$r['total_views'] . ' 次 · 截止 ' . $endStr . '</span></div>'
               . '<div style="margin:8px 0;font-size:13px;white-space:pre-wrap;color:#374151">' . h($r['content']) . '</div>'
               . '<div style="display:flex;gap:8px;flex-wrap:wrap">'
               . '<a class="b sm" href="admin.php?page=notices&edit=' . $r['id'] . '" style="text-decoration:none">编辑</a>';
            if ($nStatus === 'active') {
                echo '<form method="post">' . $csrfInput . '<input type="hidden" name="act" value="notice_archive"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="back" value="notices"><button class="b sm">归档</button></form>';
            } else {
                echo '<form method="post">' . $csrfInput . '<input type="hidden" name="act" value="notice_restore"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="back" value="notices"><button class="b ok sm">恢复</button></form>';
            }
            echo '<form method="post" onsubmit="return confirm(\'永久删除该公告及统计？\')">' . $csrfInput . '<input type="hidden" name="act" value="notice_purge"><input type="hidden" name="id" value="' . $r['id'] . '"><input type="hidden" name="back" value="notices"><button class="b danger sm">永久删除</button></form>'
               . '</div></div>';
        }
    }
}

elseif ($page === 'settings') {
    $tabs = [
        'brand'    => '🎨 品牌与外观',
        'docs'     => '📄 公告板与文档',
        'upload'   => '🖼️ 图床 / 上传 API',
        'ai'       => '🤖 AI 助手',
        'push'     => '🔔 离线推送',
        'security' => '🛡️ 安全与参数',
    ];
    if (!isset($tabs[$tab])) $tab = 'brand';
    echo '<div class="subtabs">';
    foreach ($tabs as $tk => $tl) {
        echo '<a class="' . ($tab === $tk ? 'on' : '') . '" href="admin.php?page=settings&tab=' . $tk . '">' . $tl . '</a>';
    }
    echo '</div>';

    $hiddenKeys = static function (array $keys): string {
        $out = '';
        foreach ($keys as $k) $out .= '<input type="hidden" name="keys[]" value="' . h($k) . '">';
        return $out;
    };

    if ($tab === 'brand') {
        $keys = ['site_name', 'site_subtitle', 'site_version', 'theme_color', 'default_ui_mode', 'site_logo', 'site_favicon',
                 'footer_credit', 'about_website_label', 'about_website_url', 'about_blog_label', 'about_blog_url',
                 'about_contact_text', 'bing_enabled', 'bing_api_url', 'bing_img_host'];
        echo '<form method="post" enctype="multipart/form-data" class="card2">' . $csrfInput
           . '<input type="hidden" name="act" value="save_settings"><input type="hidden" name="back" value="settings"><input type="hidden" name="tab" value="brand">'
           . $hiddenKeys($keys);
        echo '<div class="tip">💡 以下所有品牌与关于页字段<b>留空即可自动沿用当前原版默认值</b>（例如默认名称 <code>iLykChat</code>、默认图标 <code>/logo.jpeg</code>）。关于页链接若填 <code>-</code> 可隐藏对应行。</div>';
        echo '<div class="form-grid">';
        echo '<div><label>网站名称（留空默认 iLykChat）</label><input name="s[site_name]" value="' . h($S['site_name']) . '" placeholder="iLykChat"></div>';
        echo '<div><label>站点副标题 / 标语</label><input name="s[site_subtitle]" value="' . h($S['site_subtitle']) . '" placeholder="安全 · 私密 · 实时"></div>';
        echo '<div><label>显示版本号</label><input name="s[site_version]" value="' . h($S['site_version']) . '" placeholder="v2.0.0"></div>';
        echo '<div><label>主题色（HEX）</label><input name="s[theme_color]" value="' . h($S['theme_color']) . '" placeholder="#07C160"></div>';
        echo '<div><label>新访客默认界面风格</label><select name="s[default_ui_mode]">';
        foreach (['liquid' => '液态玻璃（Liquid Glass）', 'modern' => '新潮（Modern）', 'simple' => '简洁（Simple）'] as $mk => $ml) {
            echo '<option value="' . $mk . '"' . ($S['default_ui_mode'] === $mk ? ' selected' : '') . '>' . $ml . '</option>';
        }
        echo '</select></div>';
        echo '<div><label>每日必应壁纸（新潮/液态玻璃背景）</label><select name="s[bing_enabled]"><option value="1"' . ($S['bing_enabled'] !== '0' ? ' selected' : '') . '>开启</option><option value="0"' . ($S['bing_enabled'] === '0' ? ' selected' : '') . '>关闭</option></select></div>';
        echo '</div>';

        echo '<h3 class="subh">🖼️ 站点 Logo 与 Favicon（支持外链或本地上传）</h3><div class="form-grid">';
        echo '<div><label>Logo 地址（留空默认 /logo.jpeg）</label><input name="s[site_logo]" value="' . h($S['site_logo']) . '" placeholder="/logo.jpeg 或 https://..."><div style="margin-top:6px"><input type="file" name="upload_logo" accept="image/*"></div><div class="dim" style="margin-top:4px">当前生效：<img src="' . h($brand['logo']) . '" style="width:28px;height:28px;vertical-align:middle;border-radius:6px;object-fit:cover"> <code>' . h($brand['logo']) . '</code></div></div>';
        echo '<div><label>Favicon 地址（留空默认 /favicon.ico）</label><input name="s[site_favicon]" value="' . h($S['site_favicon']) . '" placeholder="/favicon.ico"><div style="margin-top:6px"><input type="file" name="upload_favicon" accept="image/*,.ico"></div><div class="dim" style="margin-top:4px">当前生效：<code>' . h($brand['favicon']) . '</code></div></div>';
        echo '</div>';

        echo '<h3 class="subh">ℹ️ 关于弹窗 & 必应壁纸接口</h3><div class="form-grid">';
        echo '<div><label>底部署名文字</label><input name="s[footer_credit]" value="' . h($S['footer_credit']) . '" placeholder="由独立开发者 Lyk 设计并维护"></div>';
        echo '<div><label>联系方式文字（填 - 隐藏）</label><input name="s[about_contact_text]" value="' . h($S['about_contact_text']) . '" placeholder="搜索 ilyktop"></div>';
        echo '<div><label>官网显示文字（填 - 隐藏）</label><input name="s[about_website_label]" value="' . h($S['about_website_label']) . '" placeholder="www.ilyk.top"></div>';
        echo '<div><label>官网链接 URL</label><input name="s[about_website_url]" value="' . h($S['about_website_url']) . '" placeholder="https://www.ilyk.top/"></div>';
        echo '<div><label>博客显示文字（填 - 隐藏）</label><input name="s[about_blog_label]" value="' . h($S['about_blog_label']) . '" placeholder="blog.ilyk.top"></div>';
        echo '<div><label>博客链接 URL</label><input name="s[about_blog_url]" value="' . h($S['about_blog_url']) . '" placeholder="https://blog.ilyk.top/"></div>';
        echo '<div><label>Bing API 地址</label><input name="s[bing_api_url]" value="' . h($S['bing_api_url']) . '"></div>';
        echo '<div><label>Bing 图片域名</label><input name="s[bing_img_host]" value="' . h($S['bing_img_host']) . '"></div>';
        echo '</div><button class="b ok">💾 保存品牌与外观设置</button></form>';
    }

    elseif ($tab === 'docs') {
        $keys = ['doc_about_md', 'doc_tos_md', 'doc_push_guide'];
        echo '<form method="post" class="card2">' . $csrfInput
           . '<input type="hidden" name="act" value="save_settings"><input type="hidden" name="back" value="settings"><input type="hidden" name="tab" value="docs">'
           . $hiddenKeys($keys);
        echo '<div class="tip">💡 支持 Markdown 语法与 <code>{{SITE_NAME}}</code> 占位符。任意一项留空即自动回退到 <code>defaults/</code> 里的内置默认内容。</div>';
        echo '<label>📢 站内公告板 / 导航页内容（原 about.md，「我的」页公告入口）</label>'
           . '<textarea name="s[doc_about_md]" rows="9" placeholder="留空自动使用 defaults/about.md">' . h($S['doc_about_md']) . '</textarea>';
        echo '<label>📜 隐私政策与服务条款（原 tos.md，登录/注册勾选查看）</label>'
           . '<textarea name="s[doc_tos_md]" rows="9" placeholder="留空自动使用 defaults/tos.md">' . h($S['doc_tos_md']) . '</textarea>';
        echo '<label>🔔 各平台离线推送教程（原 push_guide.txt）</label>'
           . '<textarea name="s[doc_push_guide]" rows="7" placeholder="留空自动使用 defaults/push_guide.txt">' . h($S['doc_push_guide']) . '</textarea>';
        echo '<button class="b ok">💾 保存文档内容</button></form>';
    }

    elseif ($tab === 'upload') {
        $keys = ['upload_driver', 'upload_max_mb', 'imgbb_api_key', 'custom_upload_url', 'custom_upload_method',
                 'custom_upload_field', 'custom_upload_headers', 'custom_upload_extra', 'custom_upload_json_path',
                 'proxy_allowed_hosts', 'proxy_referer'];
        echo '<form method="post" class="card2">' . $csrfInput
           . '<input type="hidden" name="act" value="save_settings"><input type="hidden" name="back" value="settings"><input type="hidden" name="tab" value="upload">'
           . $hiddenKeys($keys);
        echo '<div class="tip">💡 支持三种上传模式：<b>本地存储</b>（免第三方，存在私有目录经 <code>upload_serve.php</code> 输出）、<b>ImgBB</b>、以及<b>自定义通用图床 API</b>（兼容 Lsky Pro / EasyImages / Cloudflare R2 Worker / 任意 multipart 图床）。</div>';
        echo '<div class="form-grid">';
        echo '<div><label>图片上传驱动</label><select name="s[upload_driver]">';
        foreach (['local' => '💾 本地存储（免配置）', 'imgbb' => '☁️ ImgBB 图床', 'custom' => '🔧 自定义通用图床 API'] as $uk => $ul) {
            echo '<option value="' . $uk . '"' . ($S['upload_driver'] === $uk ? ' selected' : '') . '>' . $ul . '</option>';
        }
        echo '</select></div>';
        echo '<div><label>单张图片大小上限（MB）</label><input type="number" min="1" max="100" name="s[upload_max_mb]" value="' . h($S['upload_max_mb']) . '"></div>';
        echo '<div><label>ImgBB API Key（ImgBB 模式生效）</label><input name="s[imgbb_api_key]" value="' . h($S['imgbb_api_key']) . '" placeholder="填入你的 imgbb.com API Key"></div>';
        echo '<div><label>图片代理 Referer（防盗链图床用）</label><input name="s[proxy_referer]" value="' . h($S['proxy_referer']) . '" placeholder="https://imgbb.com"></div>';
        echo '</div>';

        echo '<h3 class="subh">🔧 自定义图床 API 配置（选择「自定义」时生效）</h3><div class="form-grid">';
        echo '<div><label>上传接口 URL</label><input name="s[custom_upload_url]" value="' . h($S['custom_upload_url']) . '" placeholder="https://img.example.com/api/v1/upload"></div>';
        echo '<div><label>请求方法</label><select name="s[custom_upload_method]"><option value="POST"' . ($S['custom_upload_method'] !== 'PUT' ? ' selected' : '') . '>POST</option><option value="PUT"' . ($S['custom_upload_method'] === 'PUT' ? ' selected' : '') . '>PUT</option></select></div>';
        echo '<div><label>文件表单字段名（常见：image / file）</label><input name="s[custom_upload_field]" value="' . h($S['custom_upload_field']) . '" placeholder="image"></div>';
        echo '<div><label>返回 JSON 的图片 URL 路径</label><input name="s[custom_upload_json_path]" value="' . h($S['custom_upload_json_path']) . '" placeholder="data.url 或 data.links.url"></div>';
        echo '</div>';
        echo '<label>自定义请求头（每行一条 <code>Header: Value</code>，如 <code>Authorization: Bearer xxx</code>）</label>'
           . '<textarea name="s[custom_upload_headers]" rows="3" placeholder="Accept: application/json&#10;Authorization: Bearer YOUR_TOKEN">' . h($S['custom_upload_headers']) . '</textarea>';
        echo '<label>额外表单字段（JSON 对象，如 <code>{"strategy_id":1}</code>）</label>'
           . '<textarea name="s[custom_upload_extra]" rows="2" placeholder="{}">' . h($S['custom_upload_extra']) . '</textarea>';
        echo '<label>外链图片代理允许域名白名单（逗号或换行分隔；支持主域名匹配所有子域名；留默认 ibb.co 兼容旧图）</label>'
           . '<input name="s[proxy_allowed_hosts]" value="' . h($S['proxy_allowed_hosts']) . '" placeholder="ibb.co, img.example.com">';
        echo '<br><button class="b ok">💾 保存图床与代理设置</button></form>';
    }

    elseif ($tab === 'ai') {
        $keys = ['ai_enabled', 'ai_name', 'ai_base_url', 'ai_api_key', 'ai_model', 'ai_reasoning_effort', 'ai_system_prompt'];
        echo '<form method="post" class="card2">' . $csrfInput
           . '<input type="hidden" name="act" value="save_settings"><input type="hidden" name="back" value="settings"><input type="hidden" name="tab" value="ai">'
           . $hiddenKeys($keys);
        echo '<div class="form-grid">';
        echo '<div><label>AI 助手开关</label><select name="s[ai_enabled]"><option value="1"' . ($S['ai_enabled'] !== '0' ? ' selected' : '') . '>开启</option><option value="0"' . ($S['ai_enabled'] === '0' ? ' selected' : '') . '>关闭</option></select></div>';
        echo '<div><label>AI 助手显示名称（留空默认 {站点名} AI）</label><input name="s[ai_name]" value="' . h($S['ai_name']) . '" placeholder="iLykChat AI"></div>';
        echo '<div><label>OpenAI 兼容 API Base URL</label><input name="s[ai_base_url]" value="' . h($S['ai_base_url']) . '" placeholder="https://api.openai.com/v1"></div>';
        echo '<div><label>API Key</label><input name="s[ai_api_key]" type="password" value="' . h($S['ai_api_key']) . '" placeholder="sk-..."></div>';
        echo '<div><label>模型名称（Model）</label><input name="s[ai_model]" value="' . h($S['ai_model']) . '" placeholder="GLM-4.1V-Thinking-Flash"></div>';
        echo '<div><label>深度思考强度（reasoning_effort）</label><select name="s[ai_reasoning_effort]">';
        foreach (['' => '关闭（普通模型）', 'low' => 'low', 'medium' => 'medium', 'high' => 'high'] as $ek => $el) {
            echo '<option value="' . $ek . '"' . ($S['ai_reasoning_effort'] === $ek ? ' selected' : '') . '>' . $el . '</option>';
        }
        echo '</select></div></div>';
        echo '<label>系统提示词 System Prompt（留空自动使用 defaults/ai_prompt.txt，支持 <code>{{SITE_NAME}}</code>、<code>{{AI_NAME}}</code>）</label>'
           . '<textarea name="s[ai_system_prompt]" rows="10" placeholder="留空使用内置产品手册提示词">' . h($S['ai_system_prompt']) . '</textarea>';
        echo '<button class="b ok">💾 保存 AI 设置</button></form>';
    }

    elseif ($tab === 'push') {
        $keys = [
            'push_enabled', 'vapid_subject', 'vapid_public_key', 'vapid_private_key',
            'ws_gateway_url', 'ws_internal_url',
            'fcm_project_id', 'fcm_service_account_json',
            'ntfy_url', 'ntfy_token',
        ];
        echo '<form method="post" class="card2">' . $csrfInput
           . '<input type="hidden" name="act" value="save_settings"><input type="hidden" name="back" value="settings"><input type="hidden" name="tab" value="push">'
           . $hiddenKeys($keys);
        echo '<div class="tip">💡 支持三层推送体系：① <b>Go WebSocket 实时网关</b>（零 PHP 进程占用，毫秒级推送，未配置时 App 自动降级 <code>sync_ping.php</code> 无库心跳）；② <b>Web Push（VAPID）</b>供浏览器 PWA；③ 可选 <b>Google FCM（有 GMS 手机）</b>与 <b>ntfy（零 GMS 备用通知）</b>。</div>';

        echo '<h3 class="subh" style="margin-top:4px;border:none;padding:0">⚡ Go WebSocket 实时推送网关（防 PHP 长连接卡死）</h3><div class="form-grid">';
        echo '<div><label>公网 WebSocket 地址（给安卓 App / 前端连接）</label><input name="s[ws_gateway_url]" value="' . h($S['ws_gateway_url']) . '" placeholder="wss://ws.example.com/ws"></div>';
        echo '<div><label>内网通知地址（PHP 推送事件给 Go 网关）</label><input name="s[ws_internal_url]" value="' . h($S['ws_internal_url']) . '" placeholder="http://127.0.0.1:18080/notify"></div>';
        echo '</div>';

        echo '<h3 class="subh">🌐 网页 PWA 离线推送（Web Push / VAPID）</h3><div class="form-grid">';
        echo '<div><label>Web Push 开关</label><select name="s[push_enabled]"><option value="1"' . ($S['push_enabled'] !== '0' ? ' selected' : '') . '>开启</option><option value="0"' . ($S['push_enabled'] === '0' ? ' selected' : '') . '>关闭</option></select></div>';
        echo '<div><label>VAPID Subject（联系邮箱）</label><input name="s[vapid_subject]" value="' . h($S['vapid_subject']) . '" placeholder="mailto:admin@example.com"></div>';
        echo '</div>';
        echo '<label>VAPID Public Key（公钥）</label><input name="s[vapid_public_key]" value="' . h($S['vapid_public_key']) . '">';
        echo '<label>VAPID Private Key（私钥，严格保密）</label><input name="s[vapid_private_key]" type="password" value="' . h($S['vapid_private_key']) . '">';

        echo '<h3 class="subh">📱 原生 App 推送扩展（可选：Google FCM + 零 GMS ntfy）</h3><div class="form-grid">';
        echo '<div><label>Firebase Project ID（有 GMS 手机优先走 FCM）</label><input name="s[fcm_project_id]" value="' . h($S['fcm_project_id']) . '" placeholder="选填，例如 my-chat-app"></div>';
        echo '<div><label>ntfy 推送地址（零 GMS 备用，支持 {uid} 占位）</label><input name="s[ntfy_url]" value="' . h($S['ntfy_url']) . '" placeholder="选填，如 https://ntfy.sh/ilykchat_{uid}"></div>';
        echo '<div><label>ntfy Bearer Token（选填）</label><input name="s[ntfy_token]" type="password" value="' . h($S['ntfy_token']) . '"></div>';
        echo '</div>';
        echo '<label>Firebase Service Account JSON（FCM HTTP v1 凭据，选填）</label><textarea name="s[fcm_service_account_json]" rows="4" placeholder="粘贴 Firebase 控制台下载的 service-account.json 内容">' . h($S['fcm_service_account_json']) . '</textarea>';

        echo '<div style="display:flex;gap:10px;margin-top:12px;flex-wrap:wrap"><button class="b ok">💾 保存全部推送配置</button></div></form>';
        echo '<form method="post" class="card2" onsubmit="return confirm(\'重新生成后，现有网页用户需重新授权推送通知，确定？\')">' . $csrfInput
           . '<input type="hidden" name="act" value="gen_vapid"><input type="hidden" name="back" value="settings"><input type="hidden" name="tab" value="push">'
           . '<div class="row1"><b>🔑 重新生成 VAPID 密钥对</b><span class="dim">使用服务器 OpenSSL 自动生成全新安全公私钥</span><button class="b" style="margin-left:auto">一键生成新密钥</button></div></form>';
    }

    elseif ($tab === 'security') {
        $keys = ['allow_register', 'captcha_enabled', 'login_max_attempts', 'jwt_ttl_days', 'msg_max_len', 'page_size', 'cors_origin', 'debug_mode'];
        echo '<form method="post" class="card2">' . $csrfInput
           . '<input type="hidden" name="act" value="save_settings"><input type="hidden" name="back" value="settings"><input type="hidden" name="tab" value="security">'
           . $hiddenKeys($keys);
        echo '<div class="form-grid">';
        echo '<div><label>是否开放新用户注册</label><select name="s[allow_register]"><option value="1"' . ($S['allow_register'] !== '0' ? ' selected' : '') . '>开放注册</option><option value="0"' . ($S['allow_register'] === '0' ? ' selected' : '') . '>关闭注册</option></select></div>';
        echo '<div><label>登录/注册/发朋友圈图形验证码</label><select name="s[captcha_enabled]"><option value="1"' . ($S['captcha_enabled'] !== '0' ? ' selected' : '') . '>开启（推荐）</option><option value="0"' . ($S['captcha_enabled'] === '0' ? ' selected' : '') . '>关闭</option></select></div>';
        echo '<div><label>15 分钟内登录失败限流次数</label><input type="number" min="3" max="100" name="s[login_max_attempts]" value="' . h($S['login_max_attempts']) . '"></div>';
        echo '<div><label>用户登录态（JWT）有效期（天）</label><input type="number" min="1" max="365" name="s[jwt_ttl_days]" value="' . h($S['jwt_ttl_days']) . '"></div>';
        echo '<div><label>单条消息最大字数</label><input type="number" min="100" max="20000" name="s[msg_max_len]" value="' . h($S['msg_max_len']) . '"></div>';
        echo '<div><label>聊天记录每页加载条数</label><input type="number" min="10" max="100" name="s[page_size]" value="' . h($S['page_size']) . '"></div>';
        echo '<div><label>CORS 允许来源（默认 *）</label><input name="s[cors_origin]" value="' . h($S['cors_origin']) . '"></div>';
        echo '<div><label>调试模式（线上务必关闭）</label><select name="s[debug_mode]"><option value="0"' . ($S['debug_mode'] !== '1' ? ' selected' : '') . '>关闭</option><option value="1"' . ($S['debug_mode'] === '1' ? ' selected' : '') . '>开启</option></select></div>';
        echo '</div><button class="b ok">💾 保存安全与系统参数</button></form>';
    }
}

elseif ($page === 'export') {
    $c = urlencode($csrf);
    echo '<div class="card2"><h2 class="sec" style="margin-top:0">📦 一键全站数据备份</h2>'
       . '<p class="dim" style="margin-bottom:12px">随时导出完整备份，便于迁移服务器或归档留存（不含源码，仅包含业务数据与可选本地上传图片）。</p>'
       . '<div style="display:flex;gap:10px;flex-wrap:wrap">'
       . '<a class="b ok" style="text-decoration:none" href="admin.php?export=zip&csrf=' . $c . '">📦 导出完整备份 ZIP（数据库 + 全表 JSON）</a>'
       . '<a class="b" style="text-decoration:none" href="admin.php?export=zip&uploads=1&csrf=' . $c . '">🖼️ 导出完整备份 ZIP（含本地上传图片）</a>'
       . '<a class="b" style="text-decoration:none" href="admin.php?export=sql&csrf=' . $c . '">📄 导出通用 SQL 脚本</a>';
    if (db_is_sqlite()) {
        echo '<a class="b" style="text-decoration:none" href="admin.php?export=sqlite&csrf=' . $c . '">⚡ 直接下载 SQLite 数据库热备（.sqlite）</a>';
    }
    echo '</div></div>';

    echo '<div class="card2"><h2 class="sec" style="margin-top:0">📊 按模块导出数据表（CSV / JSON）</h2><div class="tbl-wrap"><table><tr><th>模块</th><th>数据表</th><th>导出操作</th></tr>';
    foreach (EXPORT_SINGLE_TABLES as $tb => $lbl) {
        echo '<tr><td><b>' . h($lbl) . '</b></td><td><code>' . h($tb) . '</code></td><td style="display:flex;gap:8px">'
           . '<a class="b sm" style="text-decoration:none" href="admin.php?export=table&table=' . urlencode($tb) . '&fmt=csv&csrf=' . $c . '">导出 CSV</a>'
           . '<a class="b sm" style="text-decoration:none" href="admin.php?export=table&table=' . urlencode($tb) . '&fmt=json&csrf=' . $c . '">导出 JSON</a>'
           . '</td></tr>';
    }
    echo '</table></div></div>';

    echo '<div class="card2"><h2 class="sec" style="margin-top:0">⚙️ 站点配置导入 / 导出</h2>'
       . '<div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px">'
       . '<a class="b" style="text-decoration:none" href="admin.php?export=settings&csrf=' . $c . '">⬇️ 导出脱敏配置 JSON（适合公开分享）</a>'
       . '<a class="b" style="text-decoration:none" href="admin.php?export=settings&secrets=1&csrf=' . $c . '">🔐 导出完整配置 JSON（含密钥，适合换机迁移）</a>'
       . '</div>'
       . '<form method="post" enctype="multipart/form-data" class="inline">' . $csrfInput
       . '<input type="hidden" name="act" value="import_settings"><input type="hidden" name="back" value="export">'
       . '<label>从 JSON 文件恢复站点设置</label><input type="file" name="settings_file" accept=".json,application/json" required>'
       . '<button class="b ok">⬆️ 导入配置</button></form></div>';
}

elseif ($page === 'account') {
    $curUser = (string)($_SESSION['_admin_user'] ?? 'admin');
    echo '<form method="post" class="card2" style="max-width:480px">' . $csrfInput
       . '<input type="hidden" name="act" value="change_admin_pwd"><input type="hidden" name="back" value="account">'
       . '<h2 class="sec" style="margin-top:0">🔐 修改管理员账号密码</h2>'
       . '<label>当前管理员账号</label><input name="old_user" value="' . h($curUser) . '" required>'
       . '<label>当前密码</label><input name="old_pass" type="password" required>'
       . '<label>新管理员账号</label><input name="new_user" value="' . h($curUser) . '" required>'
       . '<label>新密码（至少 6 位）</label><input name="new_pass" type="password" minlength="6" required>'
       . '<label>确认新密码</label><input name="confirm_pass" type="password" minlength="6" required>'
       . '<button class="b ok">💾 更新管理员凭证</button></form>';
}
else {
    echo '<p class="dim">页面不存在</p>';
}

$body = ob_get_clean();
$nav = [
    'dashboard' => ['📊', '概览'],
    'users'     => ['👥', '用户'],
    'moments'   => ['🌐', '朋友圈'],
    'groups'    => ['🏘️', '群聊'],
    'msgs'      => ['💬', '私聊消息'],
    'gmsgs'     => ['📨', '群消息'],
    'friends'   => ['🤝', '好友关系'],
    'notices'   => ['📢', '弹窗公告'],
    'settings'  => ['🎨', '站点设置'],
    'export'    => ['📦', '备份导出'],
    'account'   => ['🔐', '管理员账号'],
];
?><!DOCTYPE html>
<html lang="zh-CN"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<link rel="icon" href="<?= h($brand['favicon']) ?>">
<title>管理后台 - <?= h($brand['name']) ?></title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{display:flex;min-height:100vh;background:#F0F2F5;font-family:'PingFang SC','Microsoft YaHei',system-ui,sans-serif;color:#0A0D14}
.side{width:210px;background:#0E1117;flex-shrink:0;display:flex;flex-direction:column;padding:18px 0}
.side .logo{color:#fff;font-weight:800;padding:0 18px 16px;font-size:15.5px;border-bottom:1px solid rgba(255,255,255,.08);display:flex;align-items:center;gap:9px}
.side .logo img{width:26px;height:26px;border-radius:7px;object-fit:cover}
.side a{display:flex;gap:9px;align-items:center;color:rgba(255,255,255,.58);padding:10px 18px;font-size:13.5px;text-decoration:none;font-weight:600}
.side a:hover{background:rgba(255,255,255,.06);color:#fff}
.side a.on{background:rgba(7,193,96,.18);color:#0FE37A}
.side .out{margin-top:auto;color:#FF8A80!important}
.main{flex:1;padding:20px;min-width:0}
.top{display:flex;align-items:center;gap:12px;margin-bottom:16px;flex-wrap:wrap}
.top h1{font-size:19px}
.sform{margin-left:auto;display:flex;gap:7px}
.sform input{height:36px;border:1.5px solid #EAECEF;border-radius:9px;padding:0 11px;font-size:13px;outline:none;background:#fff;width:210px}
.sform button{height:36px;padding:0 15px;border:none;border-radius:9px;background:#0E1117;color:#fff;font-weight:700;cursor:pointer;font-size:13px}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(160px,1fr));gap:10px}
.stat{background:#fff;border-radius:13px;padding:15px;display:flex;gap:11px;align-items:center;box-shadow:0 1px 6px rgba(0,0,0,.05)}
.stat .si{font-size:24px}.stat .sv{font-size:19px;font-weight:800}.stat .sl{font-size:11px;color:#6B7280;margin-top:2px}
.sec{font-size:14.5px;margin:18px 0 10px;color:#1F2937}
.subh{font-size:13px;margin:18px 0 8px;color:#374151;padding-top:12px;border-top:1px dashed #E5E7EB}
.card2{background:#fff;border-radius:13px;padding:16px 18px;margin-bottom:12px;box-shadow:0 1px 6px rgba(0,0,0,.05)}
.row1{display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:13.5px}
.dim{color:#6B7280;font-size:12px}
.pill{background:#EEF2FF;color:#4338CA;font-size:11px;font-weight:700;padding:2px 8px;border-radius:999px}
.tip{background:#ECFDF5;color:#065F46;border:1px solid #A7F3D0;border-radius:10px;padding:10px 13px;font-size:12.5px;line-height:1.6;margin-bottom:14px}
.warn{background:#FFFBEB;color:#92400E;border:1px solid #FDE68A;border-radius:10px;padding:10px 13px;font-size:12.5px;line-height:1.6;margin-bottom:12px}
.subtabs{display:flex;gap:8px;margin-bottom:14px;flex-wrap:wrap}
.subtabs a{padding:8px 14px;background:#fff;border:1px solid #E5E7EB;border-radius:10px;font-size:13px;font-weight:700;color:#374151;text-decoration:none}
.subtabs a.on{background:#07C160;border-color:#07C160;color:#fff}
.form-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:12px}
details{margin-top:9px}summary{cursor:pointer;font-size:12.5px;color:#07C160;font-weight:700}
.inline{margin-top:10px;padding-top:10px;border-top:1px dashed #EAECEF}
label{display:block;font-size:11px;font-weight:700;color:#4B5563;margin:10px 0 4px}
label.chk{display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;margin-top:10px}
label.chk input{width:16px;height:16px;margin:0}
input,select,textarea{width:100%;border:1.5px solid #EAECEF;border-radius:9px;padding:8px 11px;font-size:13px;outline:none;background:#FAFAFA;font-family:inherit}
input,select{height:38px}
input[type="file"]{height:auto;padding:6px 8px;background:#fff}
textarea{resize:vertical;line-height:1.55}
input:focus,select:focus,textarea:focus{border-color:#07C160;background:#fff}
.b{border:none;border-radius:9px;padding:9px 16px;font-size:12.5px;font-weight:700;cursor:pointer;margin-top:10px;background:#F3F4F6;color:#374151;display:inline-flex;align-items:center;gap:6px}
.b.ok{background:linear-gradient(135deg,#07C160,#06AD56);color:#fff}
.b.danger{background:#FFEBEE;color:#D32F2F}
.b.sm{margin:0;padding:5px 11px}
.tbl-wrap{background:#fff;border-radius:13px;overflow:auto;box-shadow:0 1px 6px rgba(0,0,0,.05)}
table{width:100%;border-collapse:collapse;font-size:12.5px;min-width:600px}
th{background:#F8F9FA;text-align:left;padding:10px 12px;color:#6B7280;font-size:11px;text-transform:uppercase;letter-spacing:.4px}
td{padding:9px 12px;border-top:1px solid #F5F6F8;word-break:break-all}
.flash{color:#fff;font-size:13px;border-radius:10px;padding:10px 14px;margin-bottom:14px;font-weight:600}
.pager{display:flex;gap:5px;margin:14px 0;flex-wrap:wrap}
.pager a{min-width:32px;height:32px;display:flex;align-items:center;justify-content:center;background:#fff;border:1px solid #EAECEF;border-radius:8px;font-size:12.5px;color:#374151;text-decoration:none;padding:0 8px;font-weight:600}
.pager a.on{background:#07C160;border-color:#07C160;color:#fff}
code{background:#F3F4F6;padding:1px 5px;border-radius:5px;font-size:12px}
@media(max-width:760px){body{flex-direction:column}.side{width:100%;flex-direction:row;flex-wrap:wrap;padding:8px 0}.side .logo{width:100%;border:none;padding:8px 14px}.side a{padding:8px 12px;font-size:12px}.side .out{margin:0 0 0 auto}}
</style></head><body>
<div class="side">
  <div class="logo"><img src="<?= h($brand['logo']) ?>" alt="" onerror="this.style.display='none'"><span><?= h($brand['name']) ?> 后台</span></div>
  <?php foreach ($nav as $k => $v): ?>
  <a class="<?= $page === $k ? 'on' : '' ?>" href="admin.php?page=<?= $k ?>"><?= $v[0] ?> <?= $v[1] ?></a>
  <?php endforeach; ?>
  <a href="index.php" target="_blank">🌐 打开前台</a>
  <a class="out" href="admin.php?act=logout">🚪 退出登录</a>
</div>
<div class="main">
  <div class="top">
    <h1><?= $nav[$page][0] ?? '📊' ?> <?= $nav[$page][1] ?? '' ?></h1>
    <?php if ($page === 'users'): ?>
    <form class="sform" method="get"><input type="hidden" name="page" value="users">
      <input name="q" value="<?= h($q) ?>" placeholder="搜索 ID / 账号ID / 用户名 / 邮箱">
      <button>搜索</button></form>
    <?php endif; ?>
  </div>
  <?= flash() ?>
  <?= $body ?>
</div>
</body></html>
