<?php
declare(strict_types=1);

/**
 * ai_clear.php — 一键清空当前用户的全部 AI 对话历史
 */
require __DIR__ . '/config.php';
send_cors();
ensure_schema();

$uid = current_uid();
if (!$uid) { http_response_code(401); echo 'unauthorized'; exit; }

header('Content-Type: application/json; charset=utf-8');
try {
    db()->prepare('DELETE FROM ai_messages WHERE user_id=?')->execute([$uid]);
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'clear failed']);
}
