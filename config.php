<?php
declare(strict_types=1);

/**
 * config.php — 应用统一引导入口（不含任何个人隐私或数据库密码）
 * 实际私有部署配置位于 data/config.php（由 install.php 生成，已加入 .gitignore）
 */

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/upload.php';

/**
 * 如果站点尚未完成安装，引导至 install.php（API 请求返回 JSON 503）
 */
if (!defined('APP_ALLOW_UNINSTALLED') && !app_is_installed()) {
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script !== 'install.php') {
        $isApi = in_array($script, ['api.php', 'sse.php', 'ai_chat.php', 'ai_clear.php', 'notice.php', 'captcha.php', 'push_guide.php'], true);
        if ($isApi) {
            http_response_code(503);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => '站点尚未安装，请先访问 install.php 完成初始化'], JSON_UNESCAPED_UNICODE);
        } else {
            header('Location: install.php');
        }
        exit;
    }
}
