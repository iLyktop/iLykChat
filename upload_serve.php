<?php
declare(strict_types=1);

/**
 * upload_serve.php — 安全输出本地上传图片与自定义站点图标（防止目录穿越，支持任意私有 data_dir）
 */
require __DIR__ . '/config.php';

$f = (string)($_GET['f'] ?? '');
// 仅允许形如 202612/abcdef1234.jpg 或 site/logo_xxx.png 的安全相对路径
if (!preg_match('#^(site|\d{6})/[a-zA-Z0-9_\-]+\.(jpg|jpeg|png|gif|webp|avif|bmp|ico)$#i', $f)) {
    http_response_code(400);
    exit('Invalid file');
}

$base = realpath(app_uploads_dir());
$full = $base ? realpath($base . '/' . $f) : false;
if (!$base || !$full || !str_starts_with($full, $base . DIRECTORY_SEPARATOR) || !is_file($full)) {
    http_response_code(404);
    exit('Not found');
}

$ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
$mimeMap = [
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
    'avif' => 'image/avif',
    'bmp'  => 'image/bmp',
    'ico'  => 'image/x-icon',
];
$ct = $mimeMap[$ext] ?? 'application/octet-stream';

$etag = '"' . sha1($full . '|' . filemtime($full) . '|' . filesize($full)) . '"';
header('ETag: ' . $etag);
header('Cache-Control: public, max-age=2592000, immutable');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');

if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    exit;
}

header('Content-Type: ' . $ct);
header('Content-Length: ' . filesize($full));
readfile($full);
exit;
