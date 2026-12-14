<?php
declare(strict_types=1);

/**
 * includes/schema.php — 统一数据库表结构与幂等迁移（同时支持 MySQL 与 SQLite）
 */

const SCHEMA_VERSION = 4;

function ensure_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;

    if (!app_is_installed()) return;

    $d = app_cache_dir();
    $drv = db_driver();
    $flag  = $d !== '' ? $d . '/schema_' . $drv . '_v' . SCHEMA_VERSION . '.ok' : '';
    if ($flag !== '' && is_file($flag)) return;

    $retry = $d !== '' ? $d . '/schema_' . $drv . '_v' . SCHEMA_VERSION . '.retry' : '';
    if ($retry !== '' && is_file($retry) && time() - (int)@filemtime($retry) < 600) return;

    if ($flag === '') {
        try {
            $v = db()->query("SELECT v FROM app_meta WHERE k='schema'")->fetchColumn();
            if ((int)$v >= SCHEMA_VERSION) return;
        } catch (Throwable $e) {}
    }

    $lock = $flag !== '' ? @fopen($d . '/schema.lock', 'c') : false;
    if ($lock) {
        flock($lock, LOCK_EX);
        if (is_file($flag)) {
            flock($lock, LOCK_UN);
            fclose($lock);
            return;
        }
    }

    try {
        $GLOBALS['__mig_fail'] = 0;
        run_migrations(db());
        if ((int)$GLOBALS['__mig_fail'] > 0) {
            error_log('[schema] ' . $GLOBALS['__mig_fail'] . ' 步迁移失败，10 分钟后重试');
            if ($retry !== '') @touch($retry);
        } else {
            db_upsert('app_meta', ['k' => 'schema', 'v' => SCHEMA_VERSION], ['k'], ['v']);
            if ($flag !== '') {
                @file_put_contents($flag, date('c'));
                if ($retry !== '') @unlink($retry);
            }
        }
    } catch (Throwable $e) {
        error_log('[schema] ' . $e->getMessage());
    } finally {
        if ($lock) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

function mig_failed(string $why): void {
    $GLOBALS['__mig_fail'] = ($GLOBALS['__mig_fail'] ?? 0) + 1;
    error_log('[schema] ' . $why);
}

function mig_has_col(PDO $pdo, string $table, string $col): bool {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $st = $pdo->query("PRAGMA table_info(`$table`)");
        foreach ($st->fetchAll() as $r) {
            if (strtolower((string)$r['name']) === strtolower($col)) return true;
        }
        return false;
    }
    $st = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=? LIMIT 1');
    $st->execute([$table, $col]);
    return (bool)$st->fetchColumn();
}

function mig_col(PDO $pdo, string $table, string $col, string $mysqlDdl, ?string $sqliteDdl = null): void {
    try {
        if (mig_has_col($pdo, $table, $col)) return;
        $isSqlite = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
        if ($isSqlite) {
            $ddl = $sqliteDdl ?? preg_replace('/\s+AFTER\s+`?[a-zA-Z0-9_]+`?/i', '', $mysqlDdl);
            $ddl = preg_replace('/\bMEDIUMTEXT\b/i', 'TEXT', $ddl);
            $ddl = preg_replace('/\bTINYINT\(\d+\)\b/i', 'INTEGER', $ddl);
            $ddl = preg_replace('/\bBIGINT(\s+UNSIGNED)?\b/i', 'INTEGER', $ddl);
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN $ddl");
        } else {
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN $mysqlDdl");
        }
    } catch (Throwable $e) {
        mig_failed("$table.$col: " . $e->getMessage());
    }
}

function mig_index(PDO $pdo, string $table, array $cols, string $name, bool $unique = false): void {
    try {
        $isSqlite = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
        $list = implode(',', array_map(fn($c) => "`$c`", $cols));
        if ($isSqlite) {
            $u = $unique ? 'UNIQUE ' : '';
            $pdo->exec("CREATE {$u}INDEX IF NOT EXISTS `$name` ON `$table` ($list)");
            return;
        }
        $st = $pdo->prepare(
            "SELECT GROUP_CONCAT(column_name ORDER BY seq_in_index) AS cols
             FROM information_schema.statistics
             WHERE table_schema=DATABASE() AND table_name=? GROUP BY index_name"
        );
        $st->execute([$table]);
        $want = implode(',', $cols);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $have) {
            if ($have === $want || strpos((string)$have, $want . ',') === 0) return;
        }
        $kw = $unique ? 'UNIQUE INDEX' : 'INDEX';
        $pdo->exec("ALTER TABLE `$table` ADD {$kw} `$name` ($list)");
    } catch (Throwable $e) {
        mig_failed("index $table.$name: " . $e->getMessage());
    }
}

function mig_exec(PDO $pdo, string $sql): void {
    try {
        $pdo->exec($sql);
    } catch (Throwable $e) {
        mig_failed(substr(preg_replace('/\s+/', ' ', $sql), 0, 70) . ' … ' . $e->getMessage());
    }
}

/**
 * 统一建表与升级迁移（MySQL + SQLite 完全一致的表结构与字段名）
 */
function run_migrations(?PDO $pdo = null): void {
    $pdo = $pdo ?? db();
    $isSqlite = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    $pk  = $isSqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $pkI = $isSqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY';
    $suf = $isSqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $mtxt = $isSqlite ? 'TEXT' : 'MEDIUMTEXT';
    $u64 = $isSqlite ? 'INTEGER' : 'BIGINT UNSIGNED';
    $i64 = $isSqlite ? 'INTEGER' : 'BIGINT';
    $t1  = $isSqlite ? 'INTEGER' : 'TINYINT(1)';

    // 1. 元数据 / 站点设置 / 管理员凭证
    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `app_meta` (
        `k` VARCHAR(32) PRIMARY KEY,
        `v` INT NOT NULL
    ){$suf}");

    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `site_settings` (
        `k` VARCHAR(64) PRIMARY KEY,
        `v` {$mtxt} NOT NULL,
        `updated_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");

    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `admin_credentials` (
        `id` INTEGER PRIMARY KEY,
        `username` VARCHAR(64) NOT NULL,
        `password_hash` VARCHAR(255) NOT NULL,
        `updated_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");

    // 2. 用户
    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `users` (
        `id` {$pk},
        `account_id` VARCHAR(32) NOT NULL,
        `username` VARCHAR(64) NOT NULL,
        `email` VARCHAR(128) NOT NULL,
        `password_hash` VARCHAR(255) NOT NULL,
        `gender` VARCHAR(32) NOT NULL DEFAULT 'undisclosed',
        `country` VARCHAR(64) NOT NULL DEFAULT '',
        `region` VARCHAR(64) NOT NULL DEFAULT '',
        `avatar` VARCHAR(255) NOT NULL DEFAULT '',
        `bio` VARCHAR(160) NOT NULL DEFAULT '',
        `moment_bg` VARCHAR(255) NOT NULL DEFAULT '',
        `created_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");
    mig_col($pdo, 'users', 'avatar', "avatar VARCHAR(255) NOT NULL DEFAULT '' AFTER region");
    mig_col($pdo, 'users', 'bio', "bio VARCHAR(160) NOT NULL DEFAULT '' AFTER avatar");
    mig_col($pdo, 'users', 'moment_bg', "moment_bg VARCHAR(255) NOT NULL DEFAULT '' AFTER bio");

    // 3. 好友关系
    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `friendships` (
        `id` {$pk},
        `requester_id` {$u64} NOT NULL,
        `addressee_id` {$u64} NOT NULL,
        `status` VARCHAR(16) NOT NULL DEFAULT 'pending',
        `remark` VARCHAR(64) NOT NULL DEFAULT '',
        `remark_rev` VARCHAR(64) NOT NULL DEFAULT '',
        `created_at` {$i64} NOT NULL DEFAULT 0,
        `accepted_at` {$i64} NULL DEFAULT NULL
    ){$suf}");
    mig_col($pdo, 'friendships', 'remark', "remark VARCHAR(64) NOT NULL DEFAULT '' AFTER status");
    mig_col($pdo, 'friendships', 'remark_rev', "remark_rev VARCHAR(64) NOT NULL DEFAULT '' AFTER remark");
    mig_col($pdo, 'friendships', 'accepted_at', 'accepted_at BIGINT NULL DEFAULT NULL');

    // 4. 私聊消息
    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `messages` (
        `id` {$pk},
        `sender_id` {$u64} NOT NULL,
        `receiver_id` {$u64} NOT NULL,
        `content` TEXT NOT NULL,
        `quote` TEXT NULL,
        `status` VARCHAR(16) NOT NULL DEFAULT 'normal',
        `edited_content` TEXT NULL,
        `created_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");
    mig_col($pdo, 'messages', 'quote', 'quote TEXT NULL AFTER content');

    // 5. 群组 / 成员 / 群消息
    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `groups` (
        `id` {$pk},
        `group_id` VARCHAR(32) NOT NULL,
        `name` VARCHAR(64) NOT NULL,
        `owner_id` {$u64} NOT NULL,
        `created_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");

    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `group_members` (
        `id` {$pk},
        `group_id` {$u64} NOT NULL,
        `user_id` {$u64} NOT NULL,
        `role` VARCHAR(16) NOT NULL DEFAULT 'member',
        `status` VARCHAR(16) NOT NULL DEFAULT 'active',
        `inviter_id` {$u64} NULL,
        `created_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");

    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `group_messages` (
        `id` {$pk},
        `group_id` {$u64} NOT NULL,
        `sender_id` {$u64} NOT NULL,
        `content` TEXT NOT NULL,
        `quote` TEXT NULL,
        `status` VARCHAR(16) NOT NULL DEFAULT 'normal',
        `edited_content` TEXT NULL,
        `created_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");
    mig_col($pdo, 'group_messages', 'quote', 'quote TEXT NULL AFTER content');

    // 6. 消息事件（撤回 / 编辑）
    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `msg_events` (
        `id` {$pkI},
        `table_name` VARCHAR(32) NOT NULL DEFAULT 'messages',
        `msg_id` {$u64} NOT NULL,
        `event_type` VARCHAR(16) NOT NULL,
        `new_content` TEXT NULL,
        `actor_id` {$u64} NOT NULL DEFAULT 0,
        `created_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");

    // 7. 朋友圈
    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `moments` (
        `id` {$pkI},
        `user_id` {$u64} NOT NULL,
        `content` TEXT NOT NULL,
        `images` TEXT NULL,
        `visibility` VARCHAR(20) NOT NULL DEFAULT 'friends',
        `pinned` {$t1} NOT NULL DEFAULT 0,
        `target_users` TEXT NULL,
        `created_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");
    mig_col($pdo, 'moments', 'visibility', "visibility VARCHAR(20) DEFAULT 'friends' AFTER images");
    mig_col($pdo, 'moments', 'pinned', 'pinned TINYINT(1) NOT NULL DEFAULT 0 AFTER visibility');

    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `moment_visibilities` (
        `moment_id` {$u64} NOT NULL,
        `user_id` {$u64} NOT NULL,
        PRIMARY KEY (`moment_id`, `user_id`)
    ){$suf}");

    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `moment_likes` (
        `moment_id` {$u64} NOT NULL,
        `user_id` {$u64} NOT NULL,
        PRIMARY KEY (`moment_id`, `user_id`)
    ){$suf}");

    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `moment_comments` (
        `id` {$pkI},
        `moment_id` {$u64} NOT NULL,
        `user_id` {$u64} NOT NULL,
        `content` TEXT NOT NULL,
        `image` TEXT NULL,
        `created_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");
    mig_col($pdo, 'moment_comments', 'image', 'image TEXT AFTER content');

    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `moment_privacy` (
        `user_id` {$u64} NOT NULL,
        `target_id` {$u64} NOT NULL,
        `mode` VARCHAR(10) NOT NULL DEFAULT 'deny',
        `created_at` {$i64} NOT NULL DEFAULT 0,
        PRIMARY KEY (`user_id`, `target_id`)
    ){$suf}");

    // 8. AI 对话
    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `ai_messages` (
        `id` {$pkI},
        `user_id` {$u64} NOT NULL,
        `role` VARCHAR(16) NOT NULL,
        `content` {$mtxt} NULL,
        `reasoning` {$mtxt} NULL,
        `reasoning_seconds` DECIMAL(6,1) DEFAULT 0,
        `image` TEXT NULL,
        `created_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");
    mig_col($pdo, 'ai_messages', 'reasoning', 'reasoning MEDIUMTEXT AFTER content');
    mig_col($pdo, 'ai_messages', 'reasoning_seconds', 'reasoning_seconds DECIMAL(6,1) DEFAULT 0 AFTER reasoning');

    // 9. 拉黑 / 会话置顶免打扰 / Web Push 订阅
    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `blocked_users` (
        `id` {$pkI},
        `user_id` {$u64} NOT NULL,
        `blocked_id` {$u64} NOT NULL,
        `created_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");

    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `chat_flags` (
        `user_id` {$u64} NOT NULL,
        `chat_type` VARCHAR(8) NOT NULL,
        `chat_id` {$u64} NOT NULL,
        `pinned` {$t1} NOT NULL DEFAULT 0,
        `muted` {$t1} NOT NULL DEFAULT 0,
        `created_at` {$i64} NOT NULL DEFAULT 0,
        PRIMARY KEY (`user_id`, `chat_type`, `chat_id`)
    ){$suf}");

    if ($isSqlite) {
        mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `push_subscriptions` (
            `id` INTEGER PRIMARY KEY AUTOINCREMENT,
            `user_id` INTEGER NOT NULL,
            `endpoint` TEXT NOT NULL UNIQUE,
            `p256dh` VARCHAR(255) NOT NULL,
            `auth` VARCHAR(255) NOT NULL,
            `created_at` INTEGER NOT NULL DEFAULT 0
        )");
    } else {
        mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `push_subscriptions` (
            `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `endpoint` VARCHAR(500) NOT NULL,
            `p256dh` VARCHAR(255) NOT NULL,
            `auth` VARCHAR(255) NOT NULL,
            `created_at` INT NOT NULL DEFAULT 0,
            UNIQUE KEY `uk_push_endpoint` (`endpoint`(191))
        ){$suf}");
    }

    // 10. 弹窗公告
    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `announcements` (
        `id` {$pkI},
        `title` VARCHAR(255) NOT NULL DEFAULT '',
        `content` TEXT NOT NULL,
        `type` VARCHAR(16) NOT NULL DEFAULT 'info',
        `allow_dismiss` {$t1} NOT NULL DEFAULT 1,
        `start_at` {$i64} NOT NULL DEFAULT 0,
        `end_at` {$i64} NOT NULL DEFAULT 0,
        `show_mode` VARCHAR(16) NOT NULL DEFAULT 'count',
        `show_count` INT NOT NULL DEFAULT 1,
        `status` VARCHAR(16) NOT NULL DEFAULT 'active',
        `sort_order` INT NOT NULL DEFAULT 0,
        `created_at` {$i64} NOT NULL DEFAULT 0,
        `archived_at` {$i64} NOT NULL DEFAULT 0
    ){$suf}");

    mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `announcement_views` (
        `ann_id` {$u64} NOT NULL,
        `user_id` {$u64} NOT NULL,
        `view_count` INT NOT NULL DEFAULT 0,
        `last_view_at` {$i64} NOT NULL DEFAULT 0,
        `dismissed` {$t1} NOT NULL DEFAULT 0,
        `dismissed_at` {$i64} NOT NULL DEFAULT 0,
        PRIMARY KEY (`ann_id`, `user_id`)
    ){$suf}");

    // 10.5 原生 App FCM 推送令牌表（有 GMS 设备优先走 FCM）
    if ($isSqlite) {
        mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `fcm_tokens` (
            `id` INTEGER PRIMARY KEY AUTOINCREMENT,
            `user_id` INTEGER NOT NULL,
            `token` TEXT NOT NULL UNIQUE,
            `platform` VARCHAR(16) NOT NULL DEFAULT 'android',
            `updated_at` INTEGER NOT NULL DEFAULT 0
        )");
    } else {
        mig_exec($pdo, "CREATE TABLE IF NOT EXISTS `fcm_tokens` (
            `id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `token` VARCHAR(512) NOT NULL,
            `platform` VARCHAR(16) NOT NULL DEFAULT 'android',
            `updated_at` BIGINT NOT NULL DEFAULT 0,
            UNIQUE KEY `uk_fcm_token` (`token`(191))
        ){$suf}");
    }

    // 11. 唯一索引与查询性能索引
    mig_index($pdo, 'fcm_tokens', ['user_id'], 'idx_fcm_user');
    mig_index($pdo, 'users', ['account_id'], 'uk_users_account', true);
    mig_index($pdo, 'users', ['email'], 'uk_users_email', true);
    mig_index($pdo, 'groups', ['group_id'], 'uk_groups_gid', true);
    mig_index($pdo, 'groups', ['owner_id'], 'idx_groups_owner');
    mig_index($pdo, 'group_members', ['group_id', 'user_id'], 'uk_gm_group_user', true);
    mig_index($pdo, 'group_members', ['user_id', 'status'], 'idx_gm_user_status');
    mig_index($pdo, 'blocked_users', ['user_id', 'blocked_id'], 'uk_blocked_pair', true);
    mig_index($pdo, 'blocked_users', ['blocked_id'], 'idx_blocked_target');
    mig_index($pdo, 'messages', ['sender_id', 'receiver_id', 'id'], 'idx_msg_s_r_id');
    mig_index($pdo, 'messages', ['receiver_id', 'sender_id', 'id'], 'idx_msg_r_s_id');
    mig_index($pdo, 'group_messages', ['group_id', 'id'], 'idx_gmsg_group_id');
    mig_index($pdo, 'friendships', ['requester_id', 'addressee_id', 'status'], 'idx_fr_req_addr');
    mig_index($pdo, 'friendships', ['addressee_id', 'requester_id', 'status'], 'idx_fr_addr_req');
    mig_index($pdo, 'moments', ['user_id', 'id'], 'idx_moments_user_id');
    mig_index($pdo, 'moments', ['user_id', 'pinned', 'id'], 'idx_moments_user_pinned_id');
    mig_index($pdo, 'moments', ['created_at'], 'idx_moments_created');
    mig_index($pdo, 'moment_visibilities', ['user_id'], 'idx_mv_user');
    mig_index($pdo, 'moment_comments', ['moment_id'], 'idx_mc_moment');
    mig_index($pdo, 'moment_privacy', ['mode'], 'idx_mp_mode');
    mig_index($pdo, 'ai_messages', ['user_id', 'id'], 'idx_ai_user_id');
    mig_index($pdo, 'push_subscriptions', ['user_id'], 'idx_push_user');
    mig_index($pdo, 'msg_events', ['table_name', 'msg_id'], 'idx_ev_table_msg');
    mig_index($pdo, 'msg_events', ['table_name', 'id'], 'idx_ev_table_id');
    mig_index($pdo, 'announcements', ['status', 'sort_order'], 'idx_ann_status_sort');
    mig_index($pdo, 'announcement_views', ['user_id'], 'idx_annv_user');
}
