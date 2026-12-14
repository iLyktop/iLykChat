<?php
declare(strict_types=1);

/**
 * bing.php — 必应每日壁纸（缓存写入 data/cache，支持后台开关与自定义接口地址）
 */
define('APP_ALLOW_UNINSTALLED', true);
require_once __DIR__ . '/config.php';

if (app_is_installed() && !site_setting_bool('bing_enabled', true)) {
    http_response_code(404);
    exit('Wallpaper disabled.');
}

$apiUrl    = app_is_installed() ? site_setting('bing_api_url', 'https://cn.bing.com/HPImageArchive.aspx?format=js&idx=0&n=1&mkt=zh-CN') : 'https://cn.bing.com/HPImageArchive.aspx?format=js&idx=0&n=1&mkt=zh-CN';
$imgHost   = rtrim(app_is_installed() ? site_setting('bing_img_host', 'https://cn.bing.com') : 'https://cn.bing.com', '/');
$cacheTtl  = 600;
$retryAfter = 60;
$imgKeep   = 3 * 86400;

function bing_http_get(string $url, int $timeout) {
    if (function_exists('curl_init')) {
        foreach ([true, false] as $verify) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (bing.php)',
            ]);
            $body = curl_exec($ch);
            $err  = curl_errno($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($body !== false && $body !== '' && $code >= 200 && $code < 300) return $body;
            if (!in_array($err, [35, 51, 58, 59, 60, 77, 83], true)) break;
        }
    }
    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'follow_location' => 1, 'user_agent' => 'Mozilla/5.0 (bing.php)']]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body !== false && $body !== '') return $body;
    }
    return false;
}

function bing_write_atomic(string $file, string $data): bool {
    $tmp = $file . '.' . getmypid() . '.' . mt_rand(1000, 9999) . '.tmp';
    if (@file_put_contents($tmp, $data, LOCK_EX) === false) return false;
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    return true;
}

function bing_valid_urlbase($s): bool {
    return is_string($s) && $s !== '' && strlen($s) < 200 && preg_match('#^/th\?id=[A-Za-z0-9._\-]+$#', $s) === 1;
}

function bing_etag_matches(string $etag): bool {
    $h = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim((string)$_SERVER['HTTP_IF_NONE_MATCH']) : '';
    if ($h === '') return false;
    if ($h === '*') return true;
    foreach (explode(',', $h) as $v) {
        $v = trim($v);
        if (strncmp($v, 'W/', 2) === 0) $v = substr($v, 2);
        if ($v === $etag) return true;
    }
    return false;
}

function bing_fail(string $msg = 'Failed to fetch Bing image.'): void {
    http_response_code(502);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit($msg);
}

$q = strtolower(trim((string)($_GET['q'] ?? '')));
$suffixMap = [
    'default' => '_1920x1080.jpg',
    '4k'      => '_UHD.jpg',
    'phone'   => '_1080x1920.jpg',
    'phone4k' => '_UHD.jpg',
];
$mode  = array_key_exists($q, $suffixMap) ? $q : 'default';
$proxy = isset($_GET['proxy']) && $_GET['proxy'] !== '0';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }

$dir = app_cache_dir();
$cacheFile = $dir !== '' ? $dir . '/bing_urlbase.txt' : '';
$urlbase = '';
$fresh = false;

if ($cacheFile !== '' && is_file($cacheFile)) {
    $cached = trim((string)@file_get_contents($cacheFile));
    if (bing_valid_urlbase($cached)) {
        $urlbase = $cached;
        $fresh = (time() - (int)@filemtime($cacheFile)) < $cacheTtl;
    }
}

if (!$fresh) {
    $json = bing_http_get($apiUrl, 6);
    $data = $json !== false ? json_decode($json, true) : null;
    $new  = (is_array($data) && isset($data['images'][0]['urlbase'])) ? (string)$data['images'][0]['urlbase'] : '';
    if (bing_valid_urlbase($new)) {
        $urlbase = $new;
        if ($cacheFile !== '') bing_write_atomic($cacheFile, $urlbase);
    } elseif ($urlbase !== '' && $cacheFile !== '') {
        @touch($cacheFile, time() - $cacheTtl + $retryAfter);
    }
}

if ($urlbase === '') bing_fail();

$imageUrl = $imgHost . $urlbase . $suffixMap[$mode];
$etag = '"' . md5($imageUrl . '|' . ($proxy ? 'proxy' : 'redirect')) . '"';
header('ETag: ' . $etag);
header('Cache-Control: public, max-age=300, stale-while-revalidate=600');
if (bing_etag_matches($etag)) { http_response_code(304); exit; }

if ($proxy) {
    if ($dir === '') bing_fail('Cache directory is not writable.');
    $imgFile = $dir . '/bing_img_' . md5($imageUrl) . '.jpg';
    if (!is_file($imgFile) || filesize($imgFile) < 2048) {
        $bytes = bing_http_get($imageUrl, 20);
        if ($bytes !== false && strlen($bytes) > 2048 && @getimagesizefromstring($bytes) !== false) {
            bing_write_atomic($imgFile, $bytes);
            foreach ((array)glob($dir . '/bing_img_*.jpg') as $old) {
                if ($old !== $imgFile && (time() - (int)@filemtime($old)) > $imgKeep) @unlink($old);
            }
        }
    }
    $info = is_file($imgFile) ? @getimagesize($imgFile) : false;
    if ($info === false) bing_fail();
    header('Content-Type: ' . $info['mime']);
    header('Content-Length: ' . filesize($imgFile));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') readfile($imgFile);
    exit;
}

header('Location: ' . $imageUrl, true, 302);
exit;
