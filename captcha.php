<?php
declare(strict_types=1);

/**
 * captcha.php — 图形验证码生成（使用动态 jwt_secret() 签名）
 */
require __DIR__ . '/config.php';
send_cors();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!function_exists('imagecreatetruecolor')) {
    echo json_encode(['error' => '服务器未安装 GD 扩展'], JSON_UNESCAPED_UNICODE);
    exit;
}

$chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
$code  = '';
for ($i = 0; $i < 4; $i++) {
    $code .= $chars[random_int(0, strlen($chars) - 1)];
}

$exp     = time() + 180;
$payload = $code . '|' . $exp;
$token   = base64url_encode($payload . '|' . hash_hmac('sha256', $payload, jwt_secret()));

$W = 130; $H = 46;
$img = imagecreatetruecolor($W, $H);

for ($y = 0; $y < $H; $y++) {
    $t = $y / $H;
    imageline($img, 0, $y, $W, $y,
        imagecolorallocate($img, (int)(246 - 12 * $t), (int)(252 - 8 * $t), (int)(248 - 14 * $t)));
}
for ($i = 0; $i < 220; $i++) {
    imagesetpixel($img, random_int(0, $W - 1), random_int(0, $H - 1),
        imagecolorallocate($img, random_int(150, 220), random_int(180, 235), random_int(170, 225)));
}
for ($i = 0; $i < 4; $i++) {
    imageline($img, random_int(0, $W), random_int(0, $H), random_int(0, $W), random_int(0, $H),
        imagecolorallocate($img, random_int(120, 190), random_int(170, 225), random_int(150, 210)));
}

$fontFile = '';
foreach ([
    __DIR__ . '/assets/captcha.ttf',
    '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
    '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
    '/usr/share/fonts/TTF/DejaVuSans-Bold.ttf',
    '/usr/share/fonts/truetype/freefont/FreeSansBold.ttf',
    '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
] as $f) {
    if (is_file($f) && is_readable($f)) { $fontFile = $f; break; }
}
$useTtf = ($fontFile !== '');
$slotW  = (int)(($W - 16) / 4);

for ($i = 0; $i < 4; $i++) {
    $ch = $code[$i];
    $c  = imagecolorallocate($img, random_int(20, 70), random_int(90, 150), random_int(40, 90));
    $cx = 8 + $slotW * $i + (int)($slotW / 2);
    $cy = (int)($H / 2) + random_int(-4, 4);

    if ($useTtf) {
        $size  = random_int(20, 24);
        $angle = random_int(-16, 16);
        $box   = imagettfbbox($size, $angle, $fontFile, $ch);
        $tw    = abs($box[4] - $box[0]);
        $th    = abs($box[7] - $box[1]);
        imagettftext($img, $size, $angle, (int)($cx - $tw / 2), (int)($cy + $th / 2), $c, $fontFile, $ch);
    } else {
        $tmp   = imagecreatetruecolor(20, 26);
        imagefill($tmp, 0, 0, imagecolorallocate($tmp, 255, 255, 255));
        imagestring($tmp, 5, 5, 5, $ch, imagecolorallocate($tmp, 0, 0, 0));
        $big   = imagecreatetruecolor(40, 52);
        imagecopyresampled($big, $tmp, 0, 0, 0, 0, 40, 52, 20, 26);
        imagecolortransparent($big, imagecolorallocate($big, 255, 255, 255));
        imagecopy($img, $big, $cx - 20, $cy - 26, 0, 0, 40, 52);
        imagedestroy($tmp); imagedestroy($big);
    }
}

imagerectangle($img, 0, 0, $W - 1, $H - 1, imagecolorallocate($img, 220, 232, 226));

ob_start();
imagepng($img, null, 6);
$png = (string)ob_get_clean();
imagedestroy($img);

echo json_encode([
    'token' => $token,
    'image' => 'data:image/png;base64,' . base64_encode($png),
], JSON_UNESCAPED_UNICODE);
