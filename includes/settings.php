<?php
declare(strict_types=1);

/**
 * includes/settings.php — 站点动态设置中心（留空自动回退到当前 iLykChat 默认值）
 */

const SITE_DEFAULT_BRAND = [
    'site_name'           => 'iLykChat',
    'site_subtitle'       => '安全 · 私密 · 实时',
    'site_version'        => 'v2.0.0',
    'site_logo'           => '/logo.jpeg',
    'site_favicon'        => '/favicon.ico',
    'theme_color'         => '#07C160',
    'default_ui_mode'     => 'liquid',
    'footer_credit'       => '由独立开发者 Lyk 设计并维护',
    'about_website_label' => 'www.ilyk.top',
    'about_website_url'   => 'https://www.ilyk.top/',
    'about_blog_label'    => 'blog.ilyk.top',
    'about_blog_url'      => 'https://blog.ilyk.top/',
    'about_contact_text'  => '搜索 ilyktop',
];

/** 所有合法设置键与默认值（品牌类留空会自动回退到 SITE_DEFAULT_BRAND） */
const SITE_SETTING_DEFAULTS = [
    // 品牌与外观
    'site_name'               => '',
    'site_subtitle'           => '',
    'site_version'            => '',
    'site_logo'               => '',
    'site_favicon'            => '',
    'theme_color'             => '',
    'default_ui_mode'         => 'liquid',
    'footer_credit'           => '',
    'about_website_label'     => '',
    'about_website_url'       => '',
    'about_blog_label'        => '',
    'about_blog_url'          => '',
    'about_contact_text'      => '',
    'bing_enabled'            => '1',
    'bing_api_url'            => 'https://cn.bing.com/HPImageArchive.aspx?format=js&idx=0&n=1&mkt=zh-CN',
    'bing_img_host'           => 'https://cn.bing.com',

    // 站内公告板与文档（留空自动读取 defaults/*.md / defaults/push_guide.txt）
    'doc_about_md'            => '',
    'doc_tos_md'              => '',
    'doc_push_guide'          => '',

    // 图床与图片上传
    'upload_driver'           => 'local',     // local | imgbb | custom
    'upload_max_mb'           => '32',
    'imgbb_api_key'           => '',
    'custom_upload_url'       => '',
    'custom_upload_method'    => 'POST',
    'custom_upload_field'     => 'image',
    'custom_upload_headers'   => '',          // 每行 Key: Value
    'custom_upload_extra'     => '',          // JSON 对象，如 {"token":"xxx"}
    'custom_upload_json_path' => 'data.url',  // 返回 JSON 中的图片 URL 路径
    'proxy_allowed_hosts'     => 'ibb.co',    // 允许代理的外链域名（逗号/换行分隔）
    'proxy_referer'           => 'https://imgbb.com',

    // AI 助手
    'ai_enabled'              => '1',
    'ai_name'                 => '',
    'ai_base_url'             => '',
    'ai_api_key'              => '',
    'ai_model'                => 'GLM-4.1V-Thinking-Flash',
    'ai_reasoning_effort'     => 'high',      // '' | low | medium | high
    'ai_system_prompt'        => '',          // 留空使用 defaults/ai_prompt.txt

    // Web Push / VAPID + 双模式实时推送（Go WebSocket / FCM / ntfy）
    'push_enabled'            => '1',
    'vapid_subject'           => 'mailto:admin@example.com',
    'vapid_public_key'        => '',
    'vapid_private_key'       => '',
    'ws_gateway_url'          => '',          // 公网 WebSocket 地址，如 wss://ws.example.com/ws
    'ws_internal_url'         => '',          // PHP 通知 Go 网关的内网地址，如 http://127.0.0.1:18080/notify
    'fcm_project_id'          => '',          // 可选：Firebase Project ID（海外/有 GMS 手机优先走 FCM）
    'fcm_service_account_json'=> '',          // 可选：Firebase Service Account JSON（用于 FCM HTTP v1）
    'ntfy_url'                => '',          // 可选：ntfy 推送地址（零 GMS 备用通知）
    'ntfy_token'              => '',

    // 安全与功能开关
    'allow_register'          => '1',
    'captcha_enabled'         => '1',
    'login_max_attempts'      => '8',
    'jwt_ttl_days'            => '90',
    'msg_max_len'             => '2000',
    'page_size'               => '30',
    'cors_origin'             => '*',
    'debug_mode'              => '0',
];

/** 属于敏感密钥的键名（导出配置时可选脱敏） */
const SITE_SECRET_KEYS = [
    'imgbb_api_key',
    'custom_upload_headers',
    'custom_upload_extra',
    'ai_api_key',
    'vapid_private_key',
    'fcm_service_account_json',
    'ntfy_token',
];

function site_settings_cache_file(): string {
    $d = function_exists('app_cache_dir') ? app_cache_dir() : '';
    return $d !== '' ? $d . '/site_settings.json' : '';
}

function site_settings_all(bool $forceReload = false): array {
    if (!$forceReload && isset($GLOBALS['__site_settings']) && is_array($GLOBALS['__site_settings'])) {
        return $GLOBALS['__site_settings'];
    }
    $vals = SITE_SETTING_DEFAULTS;
    if (app_is_installed()) {
        $cf = site_settings_cache_file();
        if (!$forceReload && $cf !== '' && is_file($cf)) {
            $cached = json_decode((string)@file_get_contents($cf), true);
            if (is_array($cached)) {
                foreach ($cached as $k => $v) {
                    if (array_key_exists($k, $vals)) $vals[$k] = (string)$v;
                }
                return $GLOBALS['__site_settings'] = $vals;
            }
        }
        try {
            $st = db()->query('SELECT k, v FROM site_settings');
            $dbRows = [];
            foreach ($st->fetchAll() as $r) {
                $k = (string)$r['k'];
                if (array_key_exists($k, $vals)) {
                    $vals[$k] = (string)$r['v'];
                    $dbRows[$k] = (string)$r['v'];
                }
            }
            if ($cf !== '') {
                @file_put_contents($cf, json_encode($dbRows, JSON_UNESCAPED_UNICODE), LOCK_EX);
            }
        } catch (Throwable $e) {
            // 表尚未初始化时安全回退默认值
        }
    }
    $GLOBALS['__site_settings'] = $vals;
    return $vals;
}

function site_setting(string $key, string $fallback = ''): string {
    $all = site_settings_all();
    $v = (string)($all[$key] ?? '');
    return $v !== '' ? $v : $fallback;
}

function site_setting_bool(string $key, bool $default = false): bool {
    $all = site_settings_all();
    if (!array_key_exists($key, $all) || $all[$key] === '') return $default;
    return in_array(strtolower(trim((string)$all[$key])), ['1', 'true', 'yes', 'on'], true);
}

function site_setting_int(string $key, int $default, int $min = 0, int $max = PHP_INT_MAX): int {
    $raw = site_setting($key, (string)$default);
    $n = is_numeric($raw) ? (int)$raw : $default;
    return max($min, min($max, $n));
}

function site_save_settings(array $kv, ?PDO $pdo = null): int {
    $pdo = $pdo ?? db();
    $now = time();
    $saved = 0;
    foreach ($kv as $k => $v) {
        if (!array_key_exists($k, SITE_SETTING_DEFAULTS)) continue;
        db_upsert('site_settings', [
            'k'          => (string)$k,
            'v'          => (string)$v,
            'updated_at' => $now,
        ], ['k'], ['v', 'updated_at'], $pdo);
        $saved++;
    }
    unset($GLOBALS['__site_settings']);
    $cf = site_settings_cache_file();
    if ($cf !== '' && is_file($cf)) @unlink($cf);
    return $saved;
}

/**
 * 解析站点品牌信息：若管理员留空，则自动回退到当前原版 iLykChat 默认值
 */
function site_brand(): array {
    $all = site_settings_all();
    $pick = static function (string $k) use ($all): string {
        $v = trim((string)($all[$k] ?? ''));
        return $v !== '' ? $v : (string)(SITE_DEFAULT_BRAND[$k] ?? '');
    };
    $mode = $pick('default_ui_mode');
    if (!in_array($mode, ['simple', 'modern', 'liquid'], true)) $mode = 'liquid';
    $color = $pick('theme_color');
    if (!preg_match('/^#[0-9a-fA-F]{3,8}$/', $color)) $color = SITE_DEFAULT_BRAND['theme_color'];

    return [
        'name'                => $pick('site_name'),
        'subtitle'            => $pick('site_subtitle'),
        'version'             => $pick('site_version'),
        'logo'                => $pick('site_logo'),
        'favicon'             => $pick('site_favicon'),
        'theme_color'         => $color,
        'default_ui_mode'     => $mode,
        'footer_credit'       => $pick('footer_credit'),
        'about_website_label' => $pick('about_website_label'),
        'about_website_url'   => $pick('about_website_url'),
        'about_blog_label'    => $pick('about_blog_label'),
        'about_blog_url'      => $pick('about_blog_url'),
        'about_contact_text'  => $pick('about_contact_text'),
    ];
}

/**
 * 下发给前端与原生 App 的公开配置（不含任何密钥）
 */
function site_public_config(): array {
    $b = site_brand();
    $aiConfigured = site_setting_bool('ai_enabled', true)
        && site_setting('ai_base_url') !== ''
        && site_setting('ai_api_key') !== '';
    $pushConfigured = site_setting_bool('push_enabled', true)
        && site_setting('vapid_public_key') !== ''
        && site_setting('vapid_private_key') !== '';
    $fcmConfigured = site_setting('fcm_project_id') !== ''
        && site_setting('fcm_service_account_json') !== '';

    return [
        'brand'            => $b,
        'ai_enabled'       => $aiConfigured,
        'ai_name'          => site_setting('ai_name', $b['name'] . ' AI'),
        'allow_register'   => site_setting_bool('allow_register', true),
        'captcha_enabled'  => site_setting_bool('captcha_enabled', true),
        'push_enabled'     => $pushConfigured,
        'vapid_public_key' => $pushConfigured ? site_setting('vapid_public_key') : '',
        'ws_gateway_url'   => trim(site_setting('ws_gateway_url')),
        'fcm_enabled'      => $fcmConfigured,
        'upload_max_mb'    => site_setting_int('upload_max_mb', 32, 1, 100),
        'upload_driver'    => site_setting('upload_driver', 'local'),
        'bing_enabled'     => site_setting_bool('bing_enabled', true),
        'msg_max_len'      => site_setting_int('msg_max_len', 2000, 100, 20000),
    ];
}

/**
 * 读取可编辑文档（about / tos / push_guide / ai_prompt），后台留空时回退 defaults/ 内置文件
 */
function site_get_doc(string $type): string {
    $map = [
        'about'      => ['key' => 'doc_about_md',    'file' => 'about.md'],
        'tos'        => ['key' => 'doc_tos_md',      'file' => 'tos.md'],
        'push_guide' => ['key' => 'doc_push_guide',  'file' => 'push_guide.txt'],
        'ai_prompt'  => ['key' => 'ai_system_prompt','file' => 'ai_prompt.txt'],
    ];
    if (!isset($map[$type])) return '';
    $custom = trim(site_setting($map[$type]['key']));
    $text = $custom;
    if ($text === '') {
        $f = dirname(__DIR__) . '/defaults/' . $map[$type]['file'];
        $text = is_file($f) ? (string)@file_get_contents($f) : '';
    }
    $b = site_brand();
    $aiName = site_setting('ai_name', $b['name'] . ' AI');
    return str_replace(
        ['{{SITE_NAME}}', '{{AI_NAME}}', '{{SITE_VERSION}}', '{{SITE_SUBTITLE}}'],
        [$b['name'], $aiName, $b['version'], $b['subtitle']],
        $text
    );
}
