<?php
declare(strict_types=1);

/**
 * manifest.php — 动态 PWA Web App Manifest（跟随后台站点名称、副标题、主题色与 Logo 自动更新）
 */
require __DIR__ . '/config.php';

$b = site_brand();
$logo = $b['logo'];
$ext = strtolower(pathinfo((string)parse_url($logo, PHP_URL_PATH), PATHINFO_EXTENSION));
$typeMap = [
    'png'  => 'image/png',
    'webp' => 'image/webp',
    'gif'  => 'image/gif',
    'ico'  => 'image/x-icon',
];
$iconType = $typeMap[$ext] ?? 'image/jpeg';

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: public, max-age=300');
echo json_encode([
    'name'             => $b['name'],
    'short_name'       => $b['name'],
    'description'      => $b['subtitle'],
    'start_url'        => '/index.php',
    'scope'            => '/',
    'display'          => 'standalone',
    'orientation'      => 'portrait',
    'background_color' => '#0E1117',
    'theme_color'      => $b['theme_color'],
    'icons'            => [
        ['src' => $logo, 'sizes' => '192x192', 'type' => $iconType, 'purpose' => 'any'],
        ['src' => $logo, 'sizes' => '512x512', 'type' => $iconType, 'purpose' => 'any'],
        ['src' => $logo, 'sizes' => '180x180', 'type' => $iconType, 'purpose' => 'any'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
