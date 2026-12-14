<?php
declare(strict_types=1);

/**
 * sync_ping.php — 零数据库连接极速信号检查端点（<2ms，纯 PHP 虚拟主机防长连接打爆进程池方案）
 *
 * 原理：
 *   - 仅做内存级 HS256 JWT 验签 + 读取几十字节的 sig_{uid}_{c,r,g} 信号文件，全程不连接 SQLite/MySQL；
 *   - 单个 PHP 进程每秒可处理数百次心跳，彻底避免 sse.php 55 秒长连接耗尽 PHP-FPM 进程池；
 *   - 移动端 / 前端对比返回的 c/r/g 字符串变化后，再按需请求 api.php 拉取增量数据。
 */
require __DIR__ . '/config.php';
send_cors();

$uid = current_uid();
if (!$uid) err_out('未登录', 401);

$sig = sig_read($uid);
$wsUrl = trim(site_setting('ws_gateway_url'));

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
json_out([
    'c'      => $sig['c'],
    'r'      => $sig['r'],
    'g'      => $sig['g'],
    'ts'     => time(),
    'ws_url' => $wsUrl,
]);
