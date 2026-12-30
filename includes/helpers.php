<?php
declare(strict_types=1);

/**
 * includes/helpers.php — 全局基础设施：路径、CORS、JWT、鉴权、验证码、实时信号、限流、通用查询
 */

function app_data_dir(): string {
    $cfg = app_config();
    $d = (string)($cfg['data_dir'] ?? '');
    if ($d === '') {
        $d = dirname(__DIR__) . '/data';
    } elseif ($d[0] !== '/' && !preg_match('/^[A-Za-z]:[\\\\\/]/', $d)) {
        $d = dirname(__DIR__) . '/' . ltrim($d, '/');
    }
    return rtrim($d, '/\\');
}

function app_cache_dir(): string {
    static $d = null;
    if ($d !== null) return $d;
    $candidates = [
        app_data_dir() . '/cache',
        dirname(__DIR__) . '/data/cache',
        rtrim(sys_get_temp_dir(), '/\\') . '/ilykchat_cache_' . substr(sha1(__DIR__), 0, 8),
    ];
    foreach ($candidates as $c) {
        if (!is_dir($c)) @mkdir($c, 0755, true);
        if (is_dir($c) && is_writable($c)) return $d = $c;
    }
    return $d = '';
}

function app_uploads_dir(): string {
    $dir = app_data_dir() . '/uploads';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    return $dir;
}

function app_debug(): bool {
    return site_setting_bool('debug_mode', false);
}

function jwt_secret(): string {
    $s = (string)(app_config()['jwt_secret'] ?? '');
    if ($s === '') {
        $s = hash('sha256', __DIR__ . '|fallback_uninstalled');
    }
    return $s;
}

function jwt_ttl(): int {
    return site_setting_int('jwt_ttl_days', 90, 1, 365) * 86400;
}

function app_page_size(): int {
    return site_setting_int('page_size', 30, 10, 100);
}

// ──────────────── CORS ────────────────
function send_cors(): void {
    $origin = trim(site_setting('cors_origin', '*'));
    if ($origin === '') $origin = '*';
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Access-Control-Max-Age: 86400');
    header('Access-Control-Expose-Headers: X-Renewed-Token, Server-Timing');
    header('Timing-Allow-Origin: ' . $origin);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        http_response_code(200);
        exit;
    }
}

// ──────────────── JWT（HS256） ────────────────
function base64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}
function base64url_decode(string $data): string {
    return (string)base64_decode(strtr($data, '-_', '+/'));
}
function jwt_encode(array $payload): string {
    $header = ['alg' => 'HS256', 'typ' => 'JWT'];
    $now = time();
    $payload['iat'] = $now;
    $payload['exp'] = $now + jwt_ttl();
    $h = base64url_encode((string)json_encode($header, JSON_UNESCAPED_UNICODE));
    $p = base64url_encode((string)json_encode($payload, JSON_UNESCAPED_UNICODE));
    $sig = hash_hmac('sha256', "$h.$p", jwt_secret(), true);
    return "$h.$p." . base64url_encode($sig);
}
function jwt_decode(?string $token): ?array {
    if (!$token) return null;
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    [$h, $p, $s] = $parts;
    $expected = base64url_encode(hash_hmac('sha256', "$h.$p", jwt_secret(), true));
    if (!hash_equals($expected, $s)) return null;
    $payload = json_decode(base64url_decode($p), true);
    if (!is_array($payload)) return null;
    if (isset($payload['exp']) && (int)$payload['exp'] < time()) return null;
    return $payload;
}

// ──────────────── 图形验证码校验 ────────────────
function captcha_verify(?string $token, ?string $input): bool {
    if (!site_setting_bool('captcha_enabled', true)) return true;
    if (!$token || !$input) return false;
    $raw = base64url_decode($token);
    if ($raw === '') return false;
    $parts = explode('|', $raw);
    if (count($parts) !== 3) return false;
    [$code, $exp, $sig] = $parts;
    if (!preg_match('/^\d+$/', $exp)) return false;
    if (!hash_equals(hash_hmac('sha256', $code . '|' . $exp, jwt_secret()), $sig)) return false;
    if ((int)$exp < time()) return false;
    if (!captcha_consume($token)) return false;
    return strtoupper(trim($input)) === strtoupper($code);
}

function captcha_consume(string $token): bool {
    $d = app_cache_dir();
    if ($d === '') return true;
    $dir = "$d/cap";
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $h = @fopen($dir . '/' . sha1($token), 'x');
    if (!$h) return false;
    fclose($h);
    return true;
}

// ──────────────── 鉴权 ────────────────
function bearer_token(): ?string {
    $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($hdr === '' && function_exists('apache_request_headers')) {
        $all = apache_request_headers();
        $hdr = $all['Authorization'] ?? $all['authorization'] ?? '';
    }
    if (is_string($hdr) && preg_match('/Bearer\s+(.+)/i', $hdr, $m)) {
        return trim($m[1]);
    }
    if (isset($_GET['token'])) return trim((string)$_GET['token']);
    return null;
}

function current_uid(): ?int {
    $payload = jwt_decode(bearer_token());
    if (!$payload || !isset($payload['uid'])) return null;
    $ttl = jwt_ttl();
    $renewThreshold = min(3 * 86400, (int)($ttl / 2));
    if (isset($payload['exp']) && (int)$payload['exp'] - time() < $renewThreshold) {
        if (!headers_sent()) {
            header('X-Renewed-Token: ' . jwt_encode(['uid' => (int)$payload['uid']]));
        }
    }
    return (int)$payload['uid'];
}

// ──────────────── 响应 ────────────────
function json_out($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Server-Timing: app;dur=' . round((microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000, 1));
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function json_out_then($data, callable $after, int $status = 200): void {
    $body = (string)json_encode($data, JSON_UNESCAPED_UNICODE);
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Server-Timing: app;dur=' . round((microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000, 1));
    ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request')) {
        echo $body;
        fastcgi_finish_request();
    } else {
        header('Content-Length: ' . strlen($body));
        header('Connection: close');
        echo $body;
        while (ob_get_level() > 0) { @ob_end_flush(); }
        @flush();
    }
    try { $after(); } catch (Throwable $e) { error_log('[after-response] ' . $e->getMessage()); }
    exit;
}

function err_out(string $msg, int $status = 400): void {
    json_out(['error' => $msg], $status);
}

function body(): array {
    $raw = file_get_contents('php://input');
    $d = json_decode((string)$raw, true);
    return is_array($d) ? $d : [];
}

// ──────────────── ID 生成 ────────────────
function gen_aid(): string {
    return 'u' . substr(bin2hex(random_bytes(5)), 0, 8)
         . substr(base_convert((string)time(), 10, 36), -3);
}
function gen_gid(): string {
    return 'g' . bin2hex(random_bytes(4))
         . substr(base_convert((string)time(), 10, 36), -4);
}

// ──────────────── 通用查询助手 ────────────────
function are_friends(int $uid, int $fid): bool {
    $st = db()->prepare(
        "SELECT 1 FROM friendships
         WHERE ((requester_id=? AND addressee_id=?) OR (requester_id=? AND addressee_id=?))
           AND status='accepted' LIMIT 1"
    );
    $st->execute([$uid, $fid, $fid, $uid]);
    return (bool)$st->fetchColumn();
}

function group_member(int $gid, int $uid): ?array {
    $st = db()->prepare('SELECT role, status FROM group_members WHERE group_id=? AND user_id=? LIMIT 1');
    $st->execute([$gid, $uid]);
    $r = $st->fetch();
    return $r ?: null;
}

function fetch_user_full(int $uid): ?array {
    $st = db()->prepare(
        'SELECT id,account_id,username,email,gender,country,region,avatar,bio,created_at FROM users WHERE id=? LIMIT 1'
    );
    $st->execute([$uid]);
    return $st->fetch() ?: null;
}

function group_active_ids(int $gid): array {
    $st = db()->prepare("SELECT user_id FROM group_members WHERE group_id=? AND status IN ('active','invited')");
    $st->execute([$gid]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

// ──────────────── 实时信号（文件信号 + Go WebSocket 网关双推送） ────────────────
function ws_gateway_notify(array $payload): void {
    $url = trim(site_setting('ws_internal_url'));
    if ($url === '' || !function_exists('curl_init')) return;
    $tok = hash('sha256', 'ws-internal|' . jwt_secret());
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 150,
        CURLOPT_TIMEOUT_MS     => 300,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-Internal-Token: ' . $tok,
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    @curl_exec($ch);
    curl_close($ch);
}

function notify_users(array $uids, string $types = 'c', ?array $push = null): void {
    $cleanUids = array_values(array_filter(array_unique(array_map('intval', $uids)), fn($u) => $u > 0));
    if (!$cleanUids) return;
    $d = app_cache_dir();
    if ($d !== '') {
        $v = sprintf('%.6f-%d', microtime(true), mt_rand(0, 99999));
        foreach ($cleanUids as $u) {
            foreach (str_split($types) as $t) @file_put_contents("$d/sig_{$u}_{$t}", $v, LOCK_EX);
        }
    }
    $wsPayload = ['uids' => $cleanUids, 'types' => $types];
    if ($push !== null) $wsPayload['push'] = $push;
    ws_gateway_notify($wsPayload);
}

function notify_all(): void {
    $d = app_cache_dir();
    if ($d !== '') @file_put_contents("$d/sig_all", sprintf('%.6f-%d', microtime(true), mt_rand(0, 99999)), LOCK_EX);
    ws_gateway_notify(['all' => true, 'types' => 'crg']);
}

/**
 * 原生移动推送分发：有 GMS/FCM 配置时走 FCM HTTP v1；可选同步推送到 ntfy Webhook
 */
function trigger_mobile_push(int $receiverId, string $title, string $body, array $data = []): void {
    // 1) FCM HTTP v1（若管理员已配置 Service Account 且用户设备已注册 FCM token）
    $projId = trim(site_setting('fcm_project_id'));
    $saRaw  = trim(site_setting('fcm_service_account_json'));
    if ($projId !== '' && $saRaw !== '' && function_exists('curl_init') && function_exists('openssl_sign')) {
        try {
            $st = db()->prepare('SELECT token FROM fcm_tokens WHERE user_id=? ORDER BY updated_at DESC LIMIT 5');
            $st->execute([$receiverId]);
            $tokens = $st->fetchAll(PDO::FETCH_COLUMN);
            if ($tokens) {
                $accessToken = fcm_get_access_token($saRaw);
                if ($accessToken !== '') {
                    $endpoint = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($projId) . '/messages:send';
                    $strData = [];
                    foreach ($data as $dk => $dv) $strData[(string)$dk] = (string)$dv;
                    foreach ($tokens as $tk) {
                        $ch = curl_init($endpoint);
                        curl_setopt_array($ch, [
                            CURLOPT_POST           => true,
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_TIMEOUT        => 8,
                            CURLOPT_HTTPHEADER     => [
                                'Authorization: Bearer ' . $accessToken,
                                'Content-Type: application/json',
                            ],
                            CURLOPT_POSTFIELDS     => json_encode([
                                'message' => [
                                    'token'        => (string)$tk,
                                    'notification' => ['title' => $title, 'body' => $body],
                                    'data'         => $strData,
                                    'android'      => ['priority' => 'HIGH'],
                                ],
                            ], JSON_UNESCAPED_UNICODE),
                        ]);
                        $resp = curl_exec($ch);
                        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                        curl_close($ch);
                        if ($code === 404 || ($code === 400 && is_string($resp) && str_contains($resp, 'UNREGISTERED'))) {
                            db()->prepare('DELETE FROM fcm_tokens WHERE token=?')->execute([(string)$tk]);
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[fcm] ' . $e->getMessage());
        }
    }

    // 2) 可选 ntfy Webhook（零 GMS 备用通知通道）
    $ntfyUrl = trim(site_setting('ntfy_url'));
    if ($ntfyUrl !== '' && function_exists('curl_init')) {
        try {
            $url = str_replace('{uid}', (string)$receiverId, $ntfyUrl);
            $hdrs = ['Title: ' . preg_replace('/[\r\n]+/', ' ', $title)];
            $ntfyTok = trim(site_setting('ntfy_token'));
            if ($ntfyTok !== '') $hdrs[] = 'Authorization: Bearer ' . $ntfyTok;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 5,
                CURLOPT_HTTPHEADER     => $hdrs,
                CURLOPT_POSTFIELDS     => $body,
            ]);
            @curl_exec($ch);
            curl_close($ch);
        } catch (Throwable $e) {}
    }
}

function fcm_get_access_token(string $saJson): string {
    $d = app_cache_dir();
    $cf = $d !== '' ? "$d/fcm_oauth.json" : '';
    if ($cf !== '' && is_file($cf)) {
        $c = json_decode((string)@file_get_contents($cf), true);
        if (is_array($c) && !empty($c['token']) && (int)($c['exp'] ?? 0) > time() + 120) {
            return (string)$c['token'];
        }
    }
    $sa = json_decode($saJson, true);
    if (!is_array($sa) || empty($sa['client_email']) || empty($sa['private_key'])) return '';
    $now = time();
    $hdr = base64url_encode((string)json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $clm = base64url_encode((string)json_encode([
        'iss'   => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
        'aud'   => 'https://oauth2.googleapis.com/token',
        'iat'   => $now,
        'exp'   => $now + 3600,
    ]));
    $sig = '';
    if (!@openssl_sign("$hdr.$clm", $sig, $sa['private_key'], OPENSSL_ALGO_SHA256)) return '';
    $jwt = "$hdr.$clm." . base64url_encode($sig);
    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]),
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    $obj = is_string($resp) ? json_decode($resp, true) : null;
    $tok = is_array($obj) ? (string)($obj['access_token'] ?? '') : '';
    if ($tok !== '' && $cf !== '') {
        @file_put_contents($cf, json_encode(['token' => $tok, 'exp' => $now + 3300]), LOCK_EX);
    }
    return $tok;
}

function sig_read(int $uid): array {
    $d = app_cache_dir();
    if ($d === '') return ['c' => '', 'r' => '', 'g' => ''];
    $all = (string)@file_get_contents("$d/sig_all");
    return [
        'c' => (string)@file_get_contents("$d/sig_{$uid}_c") . '|' . $all,
        'r' => (string)@file_get_contents("$d/sig_{$uid}_r") . '|' . $all,
        'g' => (string)@file_get_contents("$d/sig_{$uid}_g") . '|' . $all,
    ];
}

// ──────────────── 客户端 IP / 限流 / 清理 ────────────────
function client_ip(): string {
    foreach (['HTTP_CF_CONNECTING_IP', 'REMOTE_ADDR'] as $k) {
        $v = (string)($_SERVER[$k] ?? '');
        if ($v !== '' && filter_var($v, FILTER_VALIDATE_IP)) return $v;
    }
    return '0.0.0.0';
}

function rl_count(string $key, int $window): int {
    $d = app_cache_dir();
    if ($d === '') return 0;
    $raw = @file_get_contents("$d/rl_" . sha1($key));
    if ($raw === false) return 0;
    $p = explode(':', $raw) + [0, 0];
    return (time() - (int)$p[0] > $window) ? 0 : (int)$p[1];
}

function rl_add(string $key, int $window): void {
    $d = app_cache_dir();
    if ($d === '') return;
    $f = "$d/rl_" . sha1($key);
    $n = rl_count($key, $window);
    $start = $n > 0 ? (int)explode(':', (string)@file_get_contents($f))[0] : time();
    @file_put_contents($f, $start . ':' . ($n + 1), LOCK_EX);
    if (mt_rand(1, 200) === 1) cache_gc();
}

function rl_clear(string $key): void {
    $d = app_cache_dir();
    if ($d !== '') @unlink("$d/rl_" . sha1($key));
}

function cache_gc(): void {
    $d = app_cache_dir();
    if ($d === '') return;
    $old = time() - 3600;
    foreach ((array)glob("$d/rl_*") as $f) if (@filemtime($f) < $old) @unlink($f);
    foreach ((array)glob("$d/cap/*") as $f) if (@filemtime($f) < $old) @unlink($f);
    $imgOld = time() - 7 * 86400;
    foreach ((array)glob("$d/img/*") as $f) if (@filemtime($f) < $imgOld) @unlink($f);
}

// ──────────────── 统一管理员鉴权 + CSRF ────────────────
function verify_admin_login(string $u, string $p): bool {
    try {
        $st = db()->prepare('SELECT username, password_hash FROM admin_credentials WHERE id=1 LIMIT 1');
        $st->execute();
        $row = $st->fetch();
        if ($row) {
            return hash_equals((string)$row['username'], $u) && password_verify($p, (string)$row['password_hash']);
        }
    } catch (Throwable $e) {
        error_log('[admin_auth] ' . $e->getMessage());
    }
    return false;
}

function set_admin_credentials(string $u, string $plainPass, ?PDO $pdo = null): void {
    db_upsert('admin_credentials', [
        'id'            => 1,
        'username'      => $u,
        'password_hash' => password_hash($plainPass, PASSWORD_DEFAULT),
        'updated_at'    => time(),
    ], ['id'], ['username', 'password_hash', 'updated_at'], $pdo);
}

function csrf_token(): string {
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(24));
    }
    return (string)$_SESSION['_csrf'];
}

function csrf_verify(?string $tok): bool {
    return is_string($tok) && !empty($_SESSION['_csrf']) && hash_equals((string)$_SESSION['_csrf'], $tok);
}

/** 生成新的 VAPID 密钥对（依赖 minishlink/web-push；无 vendor 时回退空数组） */
function generate_vapid_keys(): ?array {
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
        if (class_exists(\Minishlink\WebPush\VAPID::class)) {
            try {
                return \Minishlink\WebPush\VAPID::createVapidKeys();
            } catch (Throwable $e) {
                error_log('[vapid] ' . $e->getMessage());
            }
        }
    }
    return null;
}
