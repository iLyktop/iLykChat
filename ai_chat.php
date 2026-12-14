<?php
declare(strict_types=1);

/**
 * ai_chat.php — 流式 AI 对话端点（全部模型参数、接口地址、Key 与系统提示词均来自后台设置）
 */
require __DIR__ . '/config.php';
send_cors();
ensure_schema();

$uid = current_uid();
if (!$uid) { http_response_code(401); echo 'unauthorized'; exit; }

$aiEnabled = site_setting_bool('ai_enabled', true);
$aiBase    = rtrim(trim(site_setting('ai_base_url')), '/');
$aiKey     = trim(site_setting('ai_api_key'));
$aiModel   = trim(site_setting('ai_model', 'GLM-4.1V-Thinking-Flash'));
$aiEffort  = trim(site_setting('ai_reasoning_effort', 'high'));

if (!$aiEnabled || $aiBase === '' || $aiKey === '') {
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache');
    echo 'data: ' . json_encode(['delta' => '⚠️ 管理员尚未启用或配置 AI 助手接口，请先在后台「AI 助手设置」中填写 API 地址与密钥。'], JSON_UNESCAPED_UNICODE) . "\n\n";
    echo 'data: ' . json_encode(['done' => true, 'created_at' => time(), 'reasoning_seconds' => 0]) . "\n\n";
    exit;
}

/** 把图片地址（含本地 upload_serve.php 与外链）转成 base64 data URI 供 AI 识图 */
function img_to_data_uri(string $url): string {
    if ($url === '' || str_starts_with($url, 'data:')) return $url;

    // 1) 本地存储图片直接从磁盘读取
    if (preg_match('#upload_serve\.php\?f=([a-zA-Z0-9_\-/\.]+)#', $url, $m)) {
        $rel = $m[1];
        $base = realpath(app_uploads_dir());
        $full = $base ? realpath($base . '/' . $rel) : false;
        if ($base && $full && str_starts_with($full, $base . DIRECTORY_SEPARATOR) && is_file($full)) {
            $bytes = @file_get_contents($full);
            if ($bytes !== false && $bytes !== '') {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $ct = $finfo ? (string)finfo_file($finfo, $full) : 'image/jpeg';
                if ($finfo) finfo_close($finfo);
                if (!str_starts_with($ct, 'image/')) $ct = 'image/jpeg';
                return 'data:' . $ct . ';base64,' . base64_encode($bytes);
            }
        }
    }

    // 2) 外链图片走 cURL 拉取
    if (!preg_match('#^https?://#i', $url)) return $url;
    $referer = trim(site_setting('proxy_referer', 'https://imgbb.com'));
    $hdrs = $referer !== '' ? ['Referer: ' . $referer] : [];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => $hdrs,
    ]);
    $data = curl_exec($ch);
    $ct   = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($data === false || $data === '') return $url;
    $ct = trim(explode(';', $ct)[0]);
    if (!$ct || !str_starts_with($ct, 'image/')) $ct = 'image/jpeg';
    return 'data:' . $ct . ';base64,' . base64_encode($data);
}

$b = json_decode((string)file_get_contents('php://input'), true) ?: [];
$content = trim((string)($b['content'] ?? ''));
$image   = trim((string)($b['image'] ?? ''));
$editId  = (int)($b['edit_id'] ?? 0);
if ($content === '' && $image === '') { http_response_code(400); echo 'empty'; exit; }

$pdo = db();

if ($editId > 0) {
    $chk = $pdo->prepare('SELECT image FROM ai_messages WHERE id=? AND user_id=? AND role=?');
    $chk->execute([$editId, $uid, 'user']);
    $row = $chk->fetch();
    if ($row !== false) {
        if ($image === '') $image = (string)($row['image'] ?? '');
        $pdo->prepare('UPDATE ai_messages SET content=?, image=? WHERE id=? AND user_id=?')
            ->execute([$content, $image, $editId, $uid]);
        $pdo->prepare('DELETE FROM ai_messages WHERE user_id=? AND id>?')
            ->execute([$uid, $editId]);
    } else {
        $editId = 0;
    }
}
if ($editId === 0) {
    $pdo->prepare('INSERT INTO ai_messages(user_id,role,content,image,created_at) VALUES(?,?,?,?,?)')
        ->execute([$uid, 'user', $content, $image, time()]);
}

$st = $pdo->prepare('SELECT role,content,image FROM ai_messages WHERE user_id=? ORDER BY id ASC');
$st->execute([$uid]);
$all = $st->fetchAll();
$start = 0;
foreach ($all as $i => $m) { if ($m['role'] === 'system') $start = $i + 1; }
$ctx = array_slice($all, $start);

$messages = [];
$sysPrompt = trim(site_get_doc('ai_prompt'));
if ($sysPrompt !== '') {
    $messages[] = ['role' => 'system', 'content' => $sysPrompt];
}
foreach ($ctx as $m) {
    if ($m['role'] === 'system') continue;
    if ($m['role'] === 'user' && !empty($m['image'])) {
        $parts = [];
        if ((string)$m['content'] !== '') $parts[] = ['type' => 'text', 'text' => (string)$m['content']];
        $parts[] = ['type' => 'image_url', 'image_url' => ['url' => img_to_data_uri((string)$m['image'])]];
        $messages[] = ['role' => 'user', 'content' => $parts];
    } else {
        $messages[] = ['role' => (string)$m['role'], 'content' => (string)$m['content']];
    }
}

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Accel-Buffering: no');
while (ob_get_level() > 0) ob_end_flush();

$payload = [
    'model'    => $aiModel,
    'messages' => $messages,
    'stream'   => true,
];
if ($aiEffort !== '' && in_array($aiEffort, ['low', 'medium', 'high'], true)) {
    $payload['reasoning_effort'] = $aiEffort;
}

$full = '';
$fullReason = '';
$sseBuf = '';
$rawAll = '';
$reasonStart = 0.0;
$reasonEnd   = 0.0;
$thinkDone   = false;

$endpoint = str_ends_with($aiBase, '/chat/completions') ? $aiBase : ($aiBase . '/chat/completions');
$ch = curl_init($endpoint);
curl_setopt_array($ch, [
    CURLOPT_POST       => true,
    CURLOPT_TIMEOUT    => 120,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $aiKey,
    ],
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$full, &$fullReason, &$sseBuf, &$rawAll, &$reasonStart, &$reasonEnd, &$thinkDone) {
        $rawAll .= $data;
        $sseBuf .= $data;
        while (($pos = strpos($sseBuf, "\n")) !== false) {
            $line = trim(substr($sseBuf, 0, $pos));
            $sseBuf = substr($sseBuf, $pos + 1);
            if ($line === '' || strpos($line, 'data:') !== 0) continue;
            $json = trim(substr($line, 5));
            if ($json === '[DONE]') continue;
            $obj = json_decode($json, true);
            $delta = $obj['choices'][0]['delta'] ?? [];
            $reason = $delta['reasoning_content'] ?? '';
            if ($reason !== '') {
                $now = microtime(true);
                if ($reasonStart === 0.0) $reasonStart = $now;
                $reasonEnd = $now;
                $fullReason .= $reason;
                echo 'data: ' . json_encode(['reasoning' => $reason], JSON_UNESCAPED_UNICODE) . "\n\n";
                @ob_flush(); @flush();
            }
            $text = $delta['content'] ?? '';
            if ($text !== '') {
                if ($reasonStart > 0.0 && !$thinkDone) { $reasonEnd = microtime(true); $thinkDone = true; }
                $full .= $text;
                echo 'data: ' . json_encode(['delta' => $text], JSON_UNESCAPED_UNICODE) . "\n\n";
                @ob_flush(); @flush();
            }
        }
        return strlen($data);
    },
]);
curl_exec($ch);
$httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr  = curl_error($ch);
curl_close($ch);

$thinkSecs = ($reasonStart > 0.0) ? round($reasonEnd - $reasonStart, 1) : 0.0;

$hadError = false;
if ($full === '' && $fullReason === '') {
    $hadError = true;
    if ($curlErr !== '') {
        $errMsg = '连接 AI 服务失败：' . $curlErr;
    } else {
        $eo = json_decode($rawAll, true);
        $errMsg = $eo['error']['message']
               ?? $eo['error']['code']
               ?? ('AI 无响应（HTTP ' . $httpCode . '）：' . mb_substr(trim($rawAll), 0, 200));
    }
    echo 'data: ' . json_encode(['delta' => '⚠️ ' . $errMsg], JSON_UNESCAPED_UNICODE) . "\n\n";
    @ob_flush(); @flush();
}

$replyTime = time();
if (!$hadError && ($full !== '' || $fullReason !== '')) {
    $pdo->prepare('INSERT INTO ai_messages(user_id,role,content,reasoning,reasoning_seconds,image,created_at) VALUES(?,?,?,?,?,?,?)')
        ->execute([$uid, 'assistant', $full, $fullReason, $thinkSecs, '', $replyTime]);
}
echo 'data: ' . json_encode(['done' => true, 'created_at' => $replyTime, 'reasoning_seconds' => $thinkSecs]) . "\n\n";
@flush();
