<?php
declare(strict_types=1);

/**
 * includes/export.php — 后台数据导出 / 全库备份 / 站点配置导入导出
 */

const EXPORT_ALL_TABLES = [
    'users', 'friendships', 'messages', 'groups', 'group_members', 'group_messages',
    'msg_events', 'moments', 'moment_visibilities', 'moment_likes', 'moment_comments',
    'moment_privacy', 'ai_messages', 'blocked_users', 'chat_flags', 'push_subscriptions',
    'announcements', 'announcement_views', 'site_settings', 'admin_credentials', 'app_meta',
];

const EXPORT_SINGLE_TABLES = [
    'users'          => '用户列表',
    'messages'       => '私聊消息',
    'group_messages' => '群聊消息',
    'groups'         => '群聊列表',
    'moments'        => '朋友圈动态',
    'friendships'    => '好友关系',
    'announcements'  => '公告记录',
    'ai_messages'    => 'AI 对话记录',
];

/** 生成通用 SQL 文本备份（兼容 MySQL 与 SQLite） */
function build_sql_dump(?PDO $pdo = null): string {
    $pdo = $pdo ?? db();
    $isSqlite = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
    $lines = [];
    $lines[] = '-- iLykChat SQL Backup';
    $lines[] = '-- Generated: ' . date('c');
    $lines[] = '-- Driver: ' . ($isSqlite ? 'sqlite' : 'mysql');
    $lines[] = '';

    foreach (EXPORT_ALL_TABLES as $t) {
        try {
            $rows = $pdo->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            continue;
        }
        $lines[] = "-- Table: `$t` (" . count($rows) . ' rows)';
        if (!$rows) {
            $lines[] = '';
            continue;
        }
        foreach ($rows as $row) {
            $cols = array_map(fn($c) => "`$c`", array_keys($row));
            $vals = array_map(static function ($v) use ($pdo): string {
                if ($v === null) return 'NULL';
                if (is_int($v) || is_float($v)) return (string)$v;
                return $pdo->quote((string)$v);
            }, array_values($row));
            $lines[] = "INSERT INTO `$t` (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ');';
        }
        $lines[] = '';
    }
    return implode("\n", $lines);
}

/** 导出纯 SQL 文件下载 */
function export_download_sql(): void {
    $sql = build_sql_dump();
    $fname = 'chat_backup_' . date('Ymd_His') . '.sql';
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . strlen($sql));
    echo $sql;
    exit;
}

/** 导出 SQLite 原始数据库文件（仅 SQLite 模式） */
function export_download_sqlite(): void {
    if (!db_is_sqlite()) {
        throw new RuntimeException('当前使用的是 MySQL 数据库，请使用 SQL 或 ZIP 全库导出');
    }
    $tmp = rtrim(sys_get_temp_dir(), '/\\') . '/chat_export_' . bin2hex(random_bytes(6)) . '.sqlite';
    @unlink($tmp);
    try {
        // 使用 SQLite 原生 VACUUM INTO 生成事务一致性快照（不中断在线读写）
        db()->exec('VACUUM INTO ' . db()->quote($tmp));
    } catch (Throwable $e) {
        // 兼容旧版 SQLite：回退为 checkpoint 后复制
        try { db()->exec('PRAGMA wal_checkpoint(TRUNCATE)'); } catch (Throwable $e2) {}
        if (!@copy(db_sqlite_path(), $tmp)) {
            throw new RuntimeException('生成 SQLite 备份快照失败');
        }
    }
    $fname = 'chat_db_' . date('Ymd_His') . '.sqlite';
    header('Content-Type: application/x-sqlite3');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

/** 一键打包全站备份 ZIP（数据库 + JSON 备份 + 可选本地上传文件） */
function export_download_zip(bool $includeUploads = false): void {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('服务器未启用 PHP ZipArchive 扩展，请改用 SQL 导出');
    }
    $tmpZip = rtrim(sys_get_temp_dir(), '/\\') . '/chat_full_' . bin2hex(random_bytes(6)) . '.zip';
    $tmpDb  = '';
    $zip = new ZipArchive();
    if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('无法创建临时 ZIP 文件');
    }

    $pdo = db();
    $meta = [
        'exported_at' => date('c'),
        'db_driver'   => db_driver(),
        'site_name'   => site_brand()['name'],
        'tables'      => [],
    ];

    // 1. 通用 SQL 备份
    $zip->addFromString('database.sql', build_sql_dump($pdo));

    // 2. 若是 SQLite，附带一份热备 .sqlite 文件
    if (db_is_sqlite()) {
        $tmpDb = rtrim(sys_get_temp_dir(), '/\\') . '/chat_snap_' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            $pdo->exec('VACUUM INTO ' . $pdo->quote($tmpDb));
        } catch (Throwable $e) {
            @copy(db_sqlite_path(), $tmpDb);
        }
        if (is_file($tmpDb)) {
            $zip->addFile($tmpDb, 'chat.sqlite');
        }
    }

    // 3. 每张表的 JSON 快照（方便跨库迁移或数据分析）
    foreach (EXPORT_ALL_TABLES as $t) {
        try {
            $rows = $pdo->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
            $meta['tables'][$t] = count($rows);
            $zip->addFromString("tables/{$t}.json", (string)json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } catch (Throwable $e) {}
    }

    // 4. 可选附带本地 uploads 目录
    if ($includeUploads) {
        $uDir = app_uploads_dir();
        if (is_dir($uDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($uDir, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $fileInfo) {
                if ($fileInfo->isFile()) {
                    $rel = ltrim(str_replace('\\', '/', substr($fileInfo->getPathname(), strlen($uDir))), '/');
                    $zip->addFile($fileInfo->getPathname(), 'uploads/' . $rel);
                }
            }
        }
    }

    $zip->addFromString('meta.json', (string)json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    $zip->close();
    if ($tmpDb !== '' && is_file($tmpDb)) @unlink($tmpDb);

    $fname = 'chat_full_backup_' . date('Ymd_His') . '.zip';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . filesize($tmpZip));
    readfile($tmpZip);
    @unlink($tmpZip);
    exit;
}

/** 单表导出（JSON / CSV，users 自动剔除 password_hash） */
function export_download_table(string $table, string $format = 'json'): void {
    if (!array_key_exists($table, EXPORT_SINGLE_TABLES)) {
        throw new RuntimeException('不支持导出该数据表');
    }
    $rows = db()->query("SELECT * FROM `$table` ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
    if ($table === 'users') {
        foreach ($rows as &$r) {
            unset($r['password_hash']);
        }
        unset($r);
    }

    $ts = date('Ymd_His');
    if ($format === 'csv') {
        $fname = "{$table}_{$ts}.csv";
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM 方便 Excel 直接打开不乱码
        if ($rows) {
            fputcsv($out, array_keys($rows[0]));
            foreach ($rows as $r) {
                fputcsv($out, array_map(fn($v) => $v === null ? '' : (string)$v, $r));
            }
        }
        fclose($out);
        exit;
    }

    $json = (string)json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    $fname = "{$table}_{$ts}.json";
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . strlen($json));
    echo $json;
    exit;
}

/** 导出站点设置 JSON（默认脱敏密钥，可选包含完整密钥用于换机迁移） */
function export_download_settings(bool $includeSecrets = false): void {
    $all = site_settings_all(true);
    if (!$includeSecrets) {
        foreach (SITE_SECRET_KEYS as $sk) {
            $all[$sk] = '';
        }
    }
    $payload = [
        'format'          => 'ilykchat_settings_v1',
        'exported_at'     => date('c'),
        'include_secrets' => $includeSecrets,
        'settings'        => $all,
    ];
    $json = (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    $fname = 'site_settings_' . date('Ymd_His') . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Length: ' . strlen($json));
    echo $json;
    exit;
}

/** 导入站点设置 JSON */
function import_settings_from_json(string $rawJson): int {
    $obj = json_decode($rawJson, true);
    if (!is_array($obj)) {
        throw new RuntimeException('JSON 格式无效');
    }
    $settings = isset($obj['settings']) && is_array($obj['settings']) ? $obj['settings'] : $obj;
    $filtered = [];
    foreach ($settings as $k => $v) {
        if (is_string($k) && array_key_exists($k, SITE_SETTING_DEFAULTS) && (is_scalar($v) || $v === null)) {
            $filtered[$k] = (string)($v ?? '');
        }
    }
    if (!$filtered) {
        throw new RuntimeException('未找到有效的站点配置字段');
    }
    return site_save_settings($filtered);
}
