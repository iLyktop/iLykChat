<?php
declare(strict_types=1);

/**
 * push_guide.php — 离线推送配置指南（优先读取后台编辑内容，留空回退 defaults/push_guide.txt）
 */
require __DIR__ . '/config.php';
send_cors();
header('Content-Type: application/json; charset=utf-8');

$raw = site_get_doc('push_guide');
if (trim($raw) === '') {
    echo json_encode([], JSON_UNESCAPED_UNICODE);
    exit;
}

$blocks = preg_split('/^\[([A-Z0-9_]+)\]\s*$/m', $raw, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
$out = [];
for ($i = 0; $i + 1 < count($blocks); $i += 2) {
    $key  = trim($blocks[$i]);
    $body = trim($blocks[$i + 1]);
    $title = ''; $recommend = false; $content = '';
    foreach (explode("\n", $body) as $line) {
        if (str_starts_with($line, 'title=')) { $title = substr($line, 6); }
        elseif (str_starts_with($line, 'recommend=')) { $recommend = (trim(substr($line, 10)) === '1'); }
        elseif (str_starts_with($line, 'content=')) { $content = substr($line, 8); }
        else { $content .= "\n" . $line; }
    }
    $out[] = ['key' => $key, 'title' => trim($title), 'recommend' => $recommend, 'content' => trim($content)];
}
echo json_encode($out, JSON_UNESCAPED_UNICODE);
