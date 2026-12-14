<?php
declare(strict_types=1);

/**
 * config.example.php — data/config.php 结构参考模板
 * 正常部署时只需访问 install.php，会自动生成 data/config.php，无需手写。
 */

return [
    // 'sqlite' 或 'mysql'
    'db_driver'    => 'sqlite',

    // SQLite 配置（db_driver = 'sqlite' 时生效；建议放在网站公开目录之外）
    'sqlite_path'  => __DIR__ . '/data/chat.sqlite',

    // MySQL 配置（db_driver = 'mysql' 时生效）
    'db_host'      => '127.0.0.1',
    'db_port'      => 3306,
    'db_name'      => 'chatapp',
    'db_user'      => 'chatapp',
    'db_pass'      => 'CHANGE_ME',
    'db_charset'   => 'utf8mb4',

    // 私有数据目录（存放缓存、本地上传图片、日志；可指向公开目录之外的目录）
    'data_dir'     => __DIR__ . '/data',

    // 随机 JWT 签名密钥（由 install.php 自动生成 64 位随机串）
    'jwt_secret'   => 'CHANGE_ME_TO_64_CHAR_RANDOM_HEX',
    'installed_at' => '',
];
