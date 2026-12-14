<?php
declare(strict_types=1);

/**
 * notice_admin.php — 兼容旧入口：公告管理已整合进统一后台 admin.php?page=notices
 */
header('Location: admin.php?page=notices');
exit;
