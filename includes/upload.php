<?php
declare(strict_types=1);

/**
 * includes/upload.php — 可配置图片上传引擎（本地存储 / ImgBB / 自定义通用图床 API）+ 动态图片代理白名单
 */

const ALLOWED_IMAGE_MIMES = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/gif'  => 'gif',
    'image/webp' => 'webp',
    'image/avif' => 'avif',
    'image/bmp'  => 'bmp',
];

const ALLOWED_ICON_MIMES = [
    'image/jpeg'               => 'jpg',
    'image/png'                => 'png',
    'image/gif'                => 'gif',
    'image/webp'               => 'webp',
    'image/x-icon'             => 'ico',
    'image/vnd.microsoft.icon' => 'ico',
];

/** 按点路径从数组/JSON 中提取字符串值（例如 data.url 或 data.0.link） */
function json_extract_path($data, string $path): string {
    $path = trim($path);
    if ($path === '') return '';
    $cur = $data;
    foreach (explode('.', $path) as $seg) {
        if (is_array($cur) && array_key_exists($seg, $cur)) {
            $cur = $cur[$seg];
        } elseif (is_array($cur) && ctype_digit($seg) && array_key_exists((int)$seg, $cur)) {
            $cur = $cur[(int)$seg];
        } else {
            return '';
        }
    }
    return is_scalar($cur) ? trim((string)$cur) : '';
}

/** 校验并处理用户上传的图片，统一返回 ['success' => true, 'data' => ['url' => ...]] */
function handle_image_upload(array $file): array {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('缺少有效的图片文件', 400);
    }
    $maxMb = site_setting_int('upload_max_mb', 32, 1, 100);
    if ((int)$file['size'] > $maxMb * 1024 * 1024) {
        throw new RuntimeException("图片不能超过 {$maxMb}MB", 400);
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? (string)finfo_file($finfo, (string)$file['tmp_name']) : '';
    if ($finfo) finfo_close($finfo);
    if (!isset(ALLOWED_IMAGE_MIMES[$mime])) {
        throw new RuntimeException('仅支持 JPG / PNG / GIF / WebP / AVIF / BMP 图片', 400);
    }

    $driver = strtolower(trim(site_setting('upload_driver', 'local')));
    if ($driver === 'imgbb') {
        return upload_via_imgbb($file, $mime);
    }
    if ($driver === 'custom') {
        return upload_via_custom_api($file, $mime);
    }
    return upload_via_local($file, $mime);
}

function upload_via_local(array $file, string $mime): array {
    $ext = ALLOWED_IMAGE_MIMES[$mime] ?? 'jpg';
    $sub = date('Ym');
    $dir = app_uploads_dir() . '/' . $sub;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException('本地上传目录不可写，请检查 data/uploads 权限', 500);
    }
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    $dest = $dir . '/' . $name;
    $moved = is_uploaded_file((string)$file['tmp_name'])
        ? @move_uploaded_file((string)$file['tmp_name'], $dest)
        : @copy((string)$file['tmp_name'], $dest);
    if (!$moved) {
        throw new RuntimeException('保存图片到本地失败', 500);
    }
    return [
        'success' => true,
        'data'    => ['url' => 'upload_serve.php?f=' . $sub . '/' . $name],
    ];
}

function upload_via_imgbb(array $file, string $mime): array {
    $key = trim(site_setting('imgbb_api_key'));
    if ($key === '') {
        throw new RuntimeException('管理员尚未配置 ImgBB API Key，请前往后台设置或切换本地存储', 503);
    }
    $cfile = new CURLFile((string)$file['tmp_name'], $mime, (string)($file['name'] ?: 'upload.jpg'));
    $ch = curl_init('https://api.imgbb.com/1/upload');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_POSTFIELDS     => ['image' => $cfile, 'key' => $key],
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) {
        $msg = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('上传到 ImgBB 失败: ' . $msg, 502);
    }
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $obj = json_decode($resp, true);
    $url = is_array($obj) ? json_extract_path($obj, 'data.url') : '';
    if ($url === '') {
        $errMsg = is_array($obj) ? (string)($obj['error']['message'] ?? $obj['error'] ?? '') : '';
        throw new RuntimeException('ImgBB 上传失败（HTTP ' . $code . '）' . ($errMsg !== '' ? ': ' . $errMsg : ''), 502);
    }
    return ['success' => true, 'data' => ['url' => $url]];
}

function upload_via_custom_api(array $file, string $mime): array {
    $url = trim(site_setting('custom_upload_url'));
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        throw new RuntimeException('管理员尚未正确配置自定义图床 API 地址', 503);
    }
    $field  = trim(site_setting('custom_upload_field', 'image')) ?: 'image';
    $method = strtoupper(trim(site_setting('custom_upload_method', 'POST')));
    if (!in_array($method, ['POST', 'PUT'], true)) $method = 'POST';

    $postFields = [
        $field => new CURLFile((string)$file['tmp_name'], $mime, (string)($file['name'] ?: 'upload.jpg')),
    ];
    $extraRaw = trim(site_setting('custom_upload_extra'));
    if ($extraRaw !== '') {
        $extra = json_decode($extraRaw, true);
        if (is_array($extra)) {
            foreach ($extra as $k => $v) {
                if (is_string($k) && $k !== '' && $k !== $field && is_scalar($v)) {
                    $postFields[$k] = (string)$v;
                }
            }
        }
    }

    $headers = [];
    $hdrRaw = trim(site_setting('custom_upload_headers'));
    if ($hdrRaw !== '') {
        foreach (preg_split('/\r?\n/', $hdrRaw) as $line) {
            $line = trim($line);
            if ($line !== '' && str_contains($line, ':')) {
                $headers[] = $line;
            }
        }
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => $postFields,
    ]);
    $resp = curl_exec($ch);
    if ($resp === false) {
        $msg = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException('自定义图床上传失败: ' . $msg, 502);
    }
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $obj = json_decode($resp, true);
    $path = trim(site_setting('custom_upload_json_path', 'data.url')) ?: 'data.url';
    $outUrl = is_array($obj) ? json_extract_path($obj, $path) : '';
    if ($outUrl === '' && is_array($obj)) {
        // 兼容常见图床返回字段自动探测
        foreach (['data.url', 'data.links.url', 'url', 'link', 'src', 'data.src'] as $cand) {
            $outUrl = json_extract_path($obj, $cand);
            if ($outUrl !== '') break;
        }
    }
    if ($outUrl === '') {
        throw new RuntimeException('自定义图床未返回有效图片 URL（HTTP ' . $code . '）', 502);
    }
    return ['success' => true, 'data' => ['url' => $outUrl]];
}

/** 后台上传站点 Logo / Favicon，返回可直接写入 site_logo / site_favicon 的地址 */
function upload_site_brand_asset(array $file, string $prefix = 'brand'): string {
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('请选择有效的图片文件');
    }
    if ((int)$file['size'] > 10 * 1024 * 1024) {
        throw new RuntimeException('图标文件不能超过 10MB');
    }
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? (string)finfo_file($finfo, (string)$file['tmp_name']) : '';
    if ($finfo) finfo_close($finfo);
    $ext = ALLOWED_ICON_MIMES[$mime] ?? '';
    if ($ext === '') {
        throw new RuntimeException('图标仅支持 PNG / JPG / WebP / GIF / ICO 格式');
    }
    $dir = app_uploads_dir() . '/site';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException('上传目录 data/uploads/site 不可写');
    }
    $safePrefix = preg_replace('/[^a-z0-9_-]/i', '', $prefix) ?: 'brand';
    $name = $safePrefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $dest = $dir . '/' . $name;
    $ok = is_uploaded_file((string)$file['tmp_name'])
        ? @move_uploaded_file((string)$file['tmp_name'], $dest)
        : @copy((string)$file['tmp_name'], $dest);
    if (!$ok) {
        throw new RuntimeException('保存图标文件失败');
    }
    return '/upload_serve.php?f=site/' . $name;
}

/**
 * 动态检查图片代理 URL 是否在允许的白名单内（防 SSRF）
 */
function proxy_is_allowed_url(string $url): bool {
    $p = parse_url($url);
    if (!$p || empty($p['host'])) return false;
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    if ($scheme !== 'https' && $scheme !== 'http') return false;
    $host = strtolower((string)$p['host']);
    if ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP)) {
        return false;
    }

    $allowedRaw = site_setting('proxy_allowed_hosts', 'ibb.co');
    $hosts = ['ibb.co'];
    foreach (preg_split('/[\s,;]+/', $allowedRaw) as $item) {
        $item = strtolower(trim($item));
        $item = preg_replace('#^https?://#', '', $item);
        $item = rtrim((string)$item, '/');
        if ($item !== '' && preg_match('/^[a-z0-9.\-]+$/', $item)) {
            $hosts[] = $item;
        }
    }
    // 如果配置了自定义图床 URL，自动将其主域名加入允许列表
    $customUrl = trim(site_setting('custom_upload_url'));
    if ($customUrl !== '') {
        $ch = strtolower((string)(parse_url($customUrl, PHP_URL_HOST) ?? ''));
        if ($ch !== '' && !filter_var($ch, FILTER_VALIDATE_IP)) {
            $hosts[] = $ch;
        }
    }

    foreach (array_unique($hosts) as $h) {
        if ($h === '*') return true;
        if ($host === $h || str_ends_with($host, '.' . $h)) return true;
    }
    return false;
}
