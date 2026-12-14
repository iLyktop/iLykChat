<?php
declare(strict_types=1);

/**
 * includes/db.php — 双引擎数据库层（SQLite WAL + MySQL PDO）与方言兼容助手
 */

function app_config_path(): string {
    return dirname(__DIR__) . '/data/config.php';
}

function app_config(): array {
    if (!isset($GLOBALS['__app_cfg'])) {
        $p = app_config_path();
        if (is_file($p)) {
            $cfg = require $p;
            $GLOBALS['__app_cfg'] = is_array($cfg) ? $cfg : [];
        } else {
            $GLOBALS['__app_cfg'] = [];
        }
    }
    return $GLOBALS['__app_cfg'];
}

function app_is_installed(): bool {
    $cfg = app_config();
    return !empty($cfg['db_driver']) && !empty($cfg['jwt_secret']);
}

function db_driver(): string {
    $d = strtolower((string)(app_config()['db_driver'] ?? 'sqlite'));
    return $d === 'mysql' ? 'mysql' : 'sqlite';
}

function db_is_sqlite(): bool {
    return db_driver() === 'sqlite';
}

function db_sqlite_path(): string {
    $cfg = app_config();
    $p = (string)($cfg['sqlite_path'] ?? '');
    if ($p === '') {
        return dirname(__DIR__) . '/data/chat.sqlite';
    }
    if ($p[0] !== '/' && !preg_match('/^[A-Za-z]:[\\\\\/]/', $p)) {
        return dirname(__DIR__) . '/' . ltrim($p, '/');
    }
    return $p;
}

/**
 * 根据传入配置创建 PDO 连接（安装向导测试连接 & 运行期复用）
 */
function db_connect_with(array $cfg): PDO {
    $driver = strtolower((string)($cfg['db_driver'] ?? 'sqlite'));
    if ($driver === 'mysql') {
        $host = (string)($cfg['db_host'] ?? '127.0.0.1');
        $port = (int)($cfg['db_port'] ?? 3306);
        $name = (string)($cfg['db_name'] ?? '');
        $user = (string)($cfg['db_user'] ?? '');
        $pass = (string)($cfg['db_pass'] ?? '');
        $charset = (string)($cfg['db_charset'] ?? 'utf8mb4');
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $name, $charset);
        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ]);
    }

    $path = (string)($cfg['sqlite_path'] ?? '');
    if ($path === '') {
        $path = dirname(__DIR__) . '/data/chat.sqlite';
    } elseif ($path[0] !== '/' && !preg_match('/^[A-Za-z]:[\\\\\/]/', $path)) {
        $path = dirname(__DIR__) . '/' . ltrim($path, '/');
    }
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 5,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA temp_store = MEMORY');
    return $pdo;
}

/** 单例 PDO */
function db(): PDO {
    if (empty($GLOBALS['__pdo'])) {
        $GLOBALS['__pdo'] = db_connect_with(app_config());
    }
    return $GLOBALS['__pdo'];
}

/** 释放数据库连接（SSE 空闲时不占用 MySQL 连接数，也不持有 SQLite 文件句柄） */
function db_release(): void {
    $GLOBALS['__pdo'] = null;
}

/** 判断是否唯一键 / 主键冲突（兼容 MySQL 1062 与 SQLite 19 / SQLSTATE 23000） */
function db_is_duplicate_error(Throwable $e): bool {
    if (!($e instanceof PDOException)) return false;
    $sqlState = (string)($e->errorInfo[0] ?? $e->getCode());
    $code = (int)($e->errorInfo[1] ?? 0);
    if ($code === 1062) return true;
    if ($sqlState === '23000' && ($code === 19 || str_contains($e->getMessage(), 'UNIQUE') || str_contains($e->getMessage(), 'Duplicate'))) {
        return true;
    }
    return false;
}

/** 判断是否未知列错误（兼容 MySQL 1054 与 SQLite no such column） */
function db_is_unknown_column(Throwable $e): bool {
    if (!($e instanceof PDOException)) return false;
    if ((int)($e->errorInfo[1] ?? 0) === 1054) return true;
    return stripos($e->getMessage(), 'no such column') !== false;
}

/**
 * 双引擎 UPSERT：
 *  - MySQL:  INSERT INTO `t` (...) VALUES (...) ON DUPLICATE KEY UPDATE ...
 *  - SQLite: INSERT INTO `t` (...) VALUES (...) ON CONFLICT(...) DO UPDATE SET ...
 *
 * @param string   $table        表名
 * @param array    $data         写入列 => 值（关联数组）
 * @param string[] $conflictCols 冲突判定列（主键或唯一索引列）
 * @param array    $updateSpec   冲突时的更新规则：
 *                               - 整数键：列名，表示更新为新写入的值（VALUES(col) / excluded.col）
 *                               - 字符串键 => 标量：直接更新为该绑定值
 *                               - 字符串键 => ['expr' => 'view_count + 1']：原始 SQL 表达式
 */
function db_upsert(string $table, array $data, array $conflictCols, array $updateSpec, ?PDO $pdo = null): void {
    $pdo = $pdo ?? db();
    $isSqlite = ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');

    $cols = array_keys($data);
    $quotedCols = array_map(fn($c) => "`$c`", $cols);
    $placeholders = implode(',', array_fill(0, count($cols), '?'));
    $params = array_values($data);

    $updates = [];
    foreach ($updateSpec as $k => $v) {
        if (is_int($k)) {
            $c = (string)$v;
            $updates[] = $isSqlite ? "`$c` = excluded.`$c`" : "`$c` = VALUES(`$c`)";
        } elseif (is_array($v) && isset($v['expr'])) {
            $updates[] = "`$k` = " . $v['expr'];
        } else {
            $updates[] = "`$k` = ?";
            $params[] = $v;
        }
    }

    if ($isSqlite) {
        $conf = implode(',', array_map(fn($c) => "`$c`", $conflictCols));
        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s) ON CONFLICT(%s) DO UPDATE SET %s',
            $table,
            implode(',', $quotedCols),
            $placeholders,
            $conf,
            implode(', ', $updates)
        );
    } else {
        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
            $table,
            implode(',', $quotedCols),
            $placeholders,
            implode(', ', $updates)
        );
    }

    $st = $pdo->prepare($sql);
    $st->execute($params);
}
