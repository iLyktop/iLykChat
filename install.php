<?php
declare(strict_types=1);

/**
 * install.php — 图形化安装向导（支持 SQLite 本地数据库 / MySQL，自动建表与安全锁定）
 */

define('APP_ALLOW_UNINSTALLED', true);
require __DIR__ . '/config.php';

$lockFile = __DIR__ . '/data/install.lock';
$alreadyInstalled = app_is_installed() || is_file($lockFile);

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

// 智能推荐 SQLite 路径：若站点上级目录可写（如 Serv00 / 独立主机），优先放公开目录之外防下载
$parentDir = dirname(__DIR__);
$parentWritable = is_dir($parentDir) && is_writable($parentDir);
$defaultSqlitePath = $parentWritable
    ? rtrim($parentDir, '/\\') . '/chatapp_data/chat.sqlite'
    : __DIR__ . '/data/chat.sqlite';
$defaultDataDir = $parentWritable
    ? rtrim($parentDir, '/\\') . '/chatapp_data'
    : __DIR__ . '/data';

// ──────────────── AJAX：测试数据库连接 ────────────────
if (!$alreadyInstalled && ($_POST['act'] ?? '') === 'test_db') {
    header('Content-Type: application/json; charset=utf-8');
    $driver = ($_POST['db_driver'] ?? 'sqlite') === 'mysql' ? 'mysql' : 'sqlite';
    try {
        if ($driver === 'mysql') {
            $cfg = [
                'db_driver'  => 'mysql',
                'db_host'    => trim((string)($_POST['db_host'] ?? '127.0.0.1')),
                'db_port'    => (int)($_POST['db_port'] ?? 3306),
                'db_name'    => trim((string)($_POST['db_name'] ?? '')),
                'db_user'    => trim((string)($_POST['db_user'] ?? '')),
                'db_pass'    => (string)($_POST['db_pass'] ?? ''),
                'db_charset' => 'utf8mb4',
            ];
            if ($cfg['db_name'] === '' || $cfg['db_user'] === '') {
                throw new RuntimeException('请填写数据库名和用户名');
            }
            $pdo = db_connect_with($cfg);
            $ver = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
            echo json_encode(['ok' => true, 'msg' => 'MySQL 连接成功（版本：' . $ver . '）'], JSON_UNESCAPED_UNICODE);
        } else {
            $sqPath = trim((string)($_POST['sqlite_path'] ?? '')) ?: $defaultSqlitePath;
            $dir = dirname($sqPath);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
                throw new RuntimeException('无法创建目录：' . $dir);
            }
            if (!is_writable($dir)) {
                throw new RuntimeException('目录不可写：' . $dir);
            }
            $existed = is_file($sqPath);
            $pdo = db_connect_with(['db_driver' => 'sqlite', 'sqlite_path' => $sqPath]);
            $ver = (string)$pdo->query('SELECT sqlite_version()')->fetchColumn();
            $pdo = null;
            if (!$existed) {
                @unlink($sqPath);
                @unlink($sqPath . '-wal');
                @unlink($sqPath . '-shm');
            }
            echo json_encode(['ok' => true, 'msg' => 'SQLite 路径可用（SQLite ' . $ver . '）'], JSON_UNESCAPED_UNICODE);
        }
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ──────────────── POST：执行安装 ────────────────
$err = '';
$doneInfo = null;
if (!$alreadyInstalled && ($_POST['act'] ?? '') === 'install') {
    try {
        $driver   = ($_POST['db_driver'] ?? 'sqlite') === 'mysql' ? 'mysql' : 'sqlite';
        $siteName = trim((string)($_POST['site_name'] ?? ''));
        $adminU   = trim((string)($_POST['admin_user'] ?? 'admin'));
        $adminP   = (string)($_POST['admin_pass'] ?? '');
        $adminP2  = (string)($_POST['admin_pass2'] ?? '');
        $upDriver = in_array($_POST['upload_driver'] ?? 'local', ['local', 'imgbb'], true) ? (string)$_POST['upload_driver'] : 'local';
        $imgbbKey = trim((string)($_POST['imgbb_api_key'] ?? ''));

        if ($adminU === '' || mb_strlen($adminU) > 64) throw new RuntimeException('请填写有效的管理员用户名');
        if (strlen($adminP) < 6) throw new RuntimeException('管理员密码至少 6 位');
        if ($adminP !== $adminP2) throw new RuntimeException('两次输入的管理员密码不一致');

        $cfg = [
            'db_driver'    => $driver,
            'jwt_secret'   => bin2hex(random_bytes(32)),
            'installed_at' => date('c'),
        ];

        if ($driver === 'mysql') {
            $cfg['db_host']    = trim((string)($_POST['db_host'] ?? '127.0.0.1'));
            $cfg['db_port']    = max(1, (int)($_POST['db_port'] ?? 3306));
            $cfg['db_name']    = trim((string)($_POST['db_name'] ?? ''));
            $cfg['db_user']    = trim((string)($_POST['db_user'] ?? ''));
            $cfg['db_pass']    = (string)($_POST['db_pass'] ?? '');
            $cfg['db_charset'] = 'utf8mb4';
            $cfg['data_dir']   = trim((string)($_POST['data_dir'] ?? '')) ?: (__DIR__ . '/data');
            if ($cfg['db_name'] === '' || $cfg['db_user'] === '') {
                throw new RuntimeException('请完整填写 MySQL 数据库名和用户名');
            }
        } else {
            $sqPath = trim((string)($_POST['sqlite_path'] ?? '')) ?: $defaultSqlitePath;
            $cfg['sqlite_path'] = $sqPath;
            $cfg['data_dir']    = trim((string)($_POST['data_dir'] ?? '')) ?: dirname($sqPath);
        }

        // 确保本地 data/ 与运行数据目录存在并带保护文件
        foreach ([__DIR__ . '/data', $cfg['data_dir'], $cfg['data_dir'] . '/cache', $cfg['data_dir'] . '/uploads', $cfg['data_dir'] . '/logs'] as $d) {
            if (!is_dir($d) && !@mkdir($d, 0755, true)) {
                throw new RuntimeException('无法创建目录：' . $d);
            }
        }
        @file_put_contents(__DIR__ . '/data/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
        @file_put_contents(__DIR__ . '/data/index.php', "<?php http_response_code(403); exit('Forbidden');\n");

        // 连接数据库并初始化表结构
        $pdo = db_connect_with($cfg);
        $GLOBALS['__mig_fail'] = 0;
        run_migrations($pdo);
        if ((int)$GLOBALS['__mig_fail'] > 0) {
            throw new RuntimeException('数据库建表过程中有步骤失败，请检查数据库权限');
        }

        // 写入管理员账号密码
        set_admin_credentials($adminU, $adminP, $pdo);

        // 写入初始站点设置 + 自动生成 VAPID 推送密钥（如已安装 web-push 依赖）
        $initSettings = [
            'upload_driver' => $upDriver,
        ];
        if ($siteName !== '') $initSettings['site_name'] = $siteName;
        if ($imgbbKey !== '') $initSettings['imgbb_api_key'] = $imgbbKey;
        $vapid = generate_vapid_keys();
        if (is_array($vapid) && !empty($vapid['publicKey']) && !empty($vapid['privateKey'])) {
            $initSettings['vapid_public_key']  = (string)$vapid['publicKey'];
            $initSettings['vapid_private_key'] = (string)$vapid['privateKey'];
        }
        site_save_settings($initSettings, $pdo);
        db_upsert('app_meta', ['k' => 'schema', 'v' => SCHEMA_VERSION], ['k'], ['v'], $pdo);

        // 写入 data/config.php 与安装锁
        $cfgExport = "<?php\ndeclare(strict_types=1);\n// 由 install.php 自动生成，请勿提交到公开 Git 仓库\nreturn " . var_export($cfg, true) . ";\n";
        if (@file_put_contents(app_config_path(), $cfgExport, LOCK_EX) === false) {
            throw new RuntimeException('无法写入 data/config.php，请检查目录权限');
        }
        @chmod(app_config_path(), 0600);
        @file_put_contents($lockFile, "installed_at=" . date('c') . "\n");

        $doneInfo = [
            'driver'     => $driver,
            'admin_user' => $adminU,
            'site_name'  => $siteName !== '' ? $siteName : SITE_DEFAULT_BRAND['site_name'],
            'has_vapid'  => !empty($vapid),
            'sqlite_in_webroot' => ($driver === 'sqlite' && str_starts_with(realpath(dirname($cfg['sqlite_path'])) ?: '', realpath(__DIR__) ?: '')),
        ];
        $alreadyInstalled = true;
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}

// ──────────────── 环境检测项 ────────────────
$checks = [
    ['PHP 版本 ≥ 8.1', version_compare(PHP_VERSION, '8.1.0', '>='), PHP_VERSION, true],
    ['PDO 扩展', extension_loaded('pdo'), extension_loaded('pdo') ? '已启用' : '未启用', true],
    ['PDO SQLite', extension_loaded('pdo_sqlite'), extension_loaded('pdo_sqlite') ? '已启用' : '未启用', false],
    ['PDO MySQL', extension_loaded('pdo_mysql'), extension_loaded('pdo_mysql') ? '已启用' : '未启用', false],
    ['cURL 扩展（AI/外链图床）', extension_loaded('curl'), extension_loaded('curl') ? '已启用' : '未启用', false],
    ['GD 扩展（图形验证码）', function_exists('imagecreatetruecolor'), function_exists('imagecreatetruecolor') ? '已启用' : '未启用', false],
    ['Fileinfo 扩展（图片校验）', extension_loaded('fileinfo'), extension_loaded('fileinfo') ? '已启用' : '未启用', true],
    ['ZipArchive（后台备份导出）', class_exists('ZipArchive'), class_exists('ZipArchive') ? '已启用' : '未启用', false],
    ['data/ 目录可写', (is_dir(__DIR__ . '/data') ? is_writable(__DIR__ . '/data') : is_writable(__DIR__)), is_writable(__DIR__ . '/data') ? '可写' : '不可写', true],
];
$hasDbDriver = extension_loaded('pdo_sqlite') || extension_loaded('pdo_mysql');
$canInstall = $hasDbDriver;
foreach ($checks as $c) {
    if ($c[3] && !$c[1]) $canInstall = false;
}
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>安装向导 - iLykChat</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{min-height:100vh;background:linear-gradient(135deg,#0A1628 0%,#0E2440 50%,#0A1628 100%);
  font-family:'PingFang SC','Microsoft YaHei',system-ui,sans-serif;color:#0A0D14;padding:28px 16px;display:flex;justify-content:center;align-items:flex-start}
.wrap{width:min(680px,100%);background:rgba(255,255,255,.97);border-radius:20px;padding:32px 28px;box-shadow:0 28px 90px rgba(0,0,0,.45)}
.hd{display:flex;align-items:center;gap:14px;padding-bottom:20px;border-bottom:1px solid #EAECEF;margin-bottom:22px}
.hd img{width:52px;height:52px;border-radius:14px;object-fit:cover;box-shadow:0 6px 18px rgba(7,193,96,.25)}
.hd h1{font-size:21px;font-weight:800}
.hd p{font-size:12.5px;color:#6B7280;margin-top:3px}
h2{font-size:14.5px;font-weight:800;color:#111827;margin:22px 0 10px;display:flex;align-items:center;gap:8px}
.checks{display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:8px;margin-bottom:8px}
.ck{display:flex;justify-content:space-between;align-items:center;background:#F8F9FA;border:1px solid #EAECEF;border-radius:10px;padding:8px 11px;font-size:12px}
.ck.ok b{color:#059669}.ck.no b{color:#DC2626}.ck.warn b{color:#D97706}
.tabs{display:flex;gap:10px;margin-bottom:14px}
.tab{flex:1;border:1.5px solid #EAECEF;border-radius:12px;padding:12px 14px;cursor:pointer;background:#FAFAFA;transition:.15s}
.tab.on{border-color:#07C160;background:#ECFDF5}
.tab strong{display:block;font-size:14px;color:#111827}
.tab span{font-size:11.5px;color:#6B7280;display:block;margin-top:3px}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
@media(max-width:560px){.grid2{grid-template-columns:1fr}}
.fg{margin-bottom:12px}
label{display:block;font-size:11.5px;font-weight:700;color:#4B5563;margin-bottom:5px}
input,select{width:100%;height:42px;border:1.5px solid #E5E7EB;border-radius:10px;padding:0 12px;font-size:13.5px;outline:none;background:#FAFAFA;font-family:inherit}
input:focus,select:focus{border-color:#07C160;background:#fff}
.hint{font-size:11.5px;color:#6B7280;margin-top:4px;line-height:1.55}
.err{background:#FEE2E2;color:#B91C1C;border:1px solid #FECACA;border-radius:11px;padding:11px 14px;font-size:13px;margin-bottom:16px;font-weight:600}
.okbox{background:#ECFDF5;color:#065F46;border:1px solid #A7F3D0;border-radius:12px;padding:16px 18px;font-size:13.5px;line-height:1.7}
.warnbox{background:#FFFBEB;color:#92400E;border:1px solid #FDE68A;border-radius:11px;padding:11px 14px;font-size:12.5px;margin-top:12px;line-height:1.6}
.rowbtn{display:flex;gap:10px;margin-top:18px;flex-wrap:wrap}
button,.abtn{height:44px;padding:0 20px;border:none;border-radius:11px;font-size:14px;font-weight:700;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;font-family:inherit}
.btn-main{background:linear-gradient(135deg,#07C160,#06AD56);color:#fff;flex:1;box-shadow:0 6px 18px rgba(7,193,96,.3)}
.btn-sec{background:#F3F4F6;color:#374151}
#test-res{font-size:12.5px;margin-top:8px;font-weight:600}
.hide{display:none}
</style>
</head>
<body>
<div class="wrap">
  <div class="hd">
    <img src="logo.jpeg" alt="logo" onerror="this.style.display='none'">
    <div>
      <h1>iLykChat 安装向导</h1>
      <p>将隐私数据与源码完全分离 · 支持 SQLite 本地库与 MySQL</p>
    </div>
  </div>

  <?php if ($doneInfo !== null): ?>
    <div class="okbox">
      <div style="font-size:16px;font-weight:800;margin-bottom:6px">✅ 安装完成！</div>
      <div>站点名称：<b><?= h($doneInfo['site_name']) ?></b></div>
      <div>数据库引擎：<b><?= strtoupper($doneInfo['driver']) ?></b></div>
      <div>管理员账号：<b><?= h($doneInfo['admin_user']) ?></b></div>
      <div>离线推送 VAPID：<b><?= $doneInfo['has_vapid'] ? '已自动生成密钥对' : '可稍后在后台手动配置' ?></b></div>
      <div style="margin-top:8px;font-size:12.5px">安装已自动锁定（<code>data/install.lock</code>），建议同时删除或保留 <code>install.php</code>。所有站点名称、Logo、公告、图床 API、AI 与导出备份均可在管理后台随时修改。</div>
    </div>
    <?php if (!empty($doneInfo['sqlite_in_webroot'])): ?>
    <div class="warnbox">
      ⚠️ 检测到 SQLite 文件位于网站公开目录下。如果你使用的是 <b>Nginx</b>，请务必在站点配置中添加 <code>location ^~ /data/ { deny all; }</code> 防止数据库文件被直接下载（Apache 已自动写入 <code>.htaccess</code> 保护）。
    </div>
    <?php endif; ?>
    <div class="rowbtn">
      <a class="abtn btn-main" href="index.php">进入聊天首页 →</a>
      <a class="abtn btn-sec" href="admin.php">进入管理后台</a>
    </div>

  <?php elseif ($alreadyInstalled): ?>
    <div class="okbox">
      <div style="font-size:16px;font-weight:800;margin-bottom:6px">🔒 站点已完成安装</div>
      <div>系统检测到 <code>data/config.php</code> 或 <code>data/install.lock</code> 已存在，安装向导已自动锁定。</div>
      <div style="margin-top:6px;font-size:12.5px">如需重新安装，请先手动备份并移除上述文件。</div>
    </div>
    <div class="rowbtn">
      <a class="abtn btn-main" href="index.php">前往首页</a>
      <a class="abtn btn-sec" href="admin.php">前往管理后台</a>
    </div>

  <?php else: ?>
    <?php if ($err !== ''): ?><div class="err">❌ <?= h($err) ?></div><?php endif; ?>

    <h2>1. 运行环境检查</h2>
    <div class="checks">
      <?php foreach ($checks as $c):
        $cls = $c[1] ? 'ok' : ($c[3] ? 'no' : 'warn'); ?>
        <div class="ck <?= $cls ?>"><span><?= h($c[0]) ?></span><b><?= $c[1] ? '✓ ' : '✗ ' ?><?= h((string)$c[2]) ?></b></div>
      <?php endforeach; ?>
    </div>

    <form method="post" id="inst-form">
      <input type="hidden" name="act" value="install">
      <input type="hidden" name="db_driver" id="db_driver" value="<?= extension_loaded('pdo_sqlite') ? 'sqlite' : 'mysql' ?>">

      <h2>2. 选择数据库</h2>
      <div class="tabs">
        <div class="tab <?= extension_loaded('pdo_sqlite') ? 'on' : '' ?>" id="tab-sqlite" onclick="pickDb('sqlite')">
          <strong>⚡ SQLite（推荐 · 零配置）</strong>
          <span>本地单文件数据库 + WAL 高并发模式，无需独立数据库服务，速度快且极易迁移备份</span>
        </div>
        <div class="tab <?= !extension_loaded('pdo_sqlite') ? 'on' : '' ?>" id="tab-mysql" onclick="pickDb('mysql')">
          <strong>🐬 MySQL / MariaDB</strong>
          <span>适合多节点部署或已有独立 MySQL 数据库服务器的环境</span>
        </div>
      </div>

      <div id="box-sqlite" class="<?= extension_loaded('pdo_sqlite') ? '' : 'hide' ?>">
        <div class="fg">
          <label>SQLite 数据库保存路径</label>
          <input name="sqlite_path" id="sqlite_path" value="<?= h((string)($_POST['sqlite_path'] ?? $defaultSqlitePath)) ?>">
          <div class="hint">
            <?= $parentWritable
              ? '✅ 已自动推荐网站公开目录之外的路径，防止被 Nginx 直接下载，也可自行修改为任意可写路径（支持相对路径如 <code>data/chat.sqlite</code>）。'
              : '提示：如果使用 Nginx，请在配置中禁止外部访问 <code>/data/</code> 目录。' ?>
          </div>
        </div>
        <div class="fg">
          <label>私有数据目录（缓存 / 本地上传图片 / 日志）</label>
          <input name="data_dir" value="<?= h((string)($_POST['data_dir'] ?? $defaultDataDir)) ?>">
        </div>
      </div>

      <div id="box-mysql" class="<?= !extension_loaded('pdo_sqlite') ? '' : 'hide' ?>">
        <div class="grid2">
          <div class="fg"><label>数据库主机</label><input name="db_host" id="db_host" value="<?= h((string)($_POST['db_host'] ?? '127.0.0.1')) ?>"></div>
          <div class="fg"><label>端口</label><input name="db_port" id="db_port" type="number" value="<?= h((string)($_POST['db_port'] ?? '3306')) ?>"></div>
        </div>
        <div class="fg"><label>数据库名</label><input name="db_name" id="db_name" value="<?= h((string)($_POST['db_name'] ?? '')) ?>" placeholder="例如 chatapp"></div>
        <div class="grid2">
          <div class="fg"><label>数据库用户名</label><input name="db_user" id="db_user" value="<?= h((string)($_POST['db_user'] ?? '')) ?>"></div>
          <div class="fg"><label>数据库密码</label><input name="db_pass" id="db_pass" type="password" value="<?= h((string)($_POST['db_pass'] ?? '')) ?>"></div>
        </div>
      </div>

      <button type="button" class="btn-sec" onclick="testDb()" style="height:36px;font-size:12.5px">🔌 测试数据库连接</button>
      <div id="test-res"></div>

      <h2>3. 站点与管理员初始化</h2>
      <div class="fg">
        <label>网站名称（选填，留空则默认显示 iLykChat）</label>
        <input name="site_name" value="<?= h((string)($_POST['site_name'] ?? '')) ?>" placeholder="留空即使用默认名称 iLykChat，安装后随时可在后台修改">
      </div>
      <div class="grid2">
        <div class="fg"><label>管理员账号 *</label><input name="admin_user" value="<?= h((string)($_POST['admin_user'] ?? 'admin')) ?>" required></div>
        <div class="fg">
          <label>默认图片上传方式</label>
          <select name="upload_driver" id="up_drv" onchange="document.getElementById('imgbb-row').classList.toggle('hide',this.value!=='imgbb')">
            <option value="local" selected>本地存储（免配置，存至私有目录）</option>
            <option value="imgbb">ImgBB 图床（需填 API Key）</option>
          </select>
        </div>
      </div>
      <div class="fg hide" id="imgbb-row">
        <label>ImgBB API Key（也可稍后在后台填写或改用自定义图床）</label>
        <input name="imgbb_api_key" value="<?= h((string)($_POST['imgbb_api_key'] ?? '')) ?>" placeholder="选填">
      </div>
      <div class="grid2">
        <div class="fg"><label>管理员密码 *（至少 6 位）</label><input name="admin_pass" type="password" required minlength="6"></div>
        <div class="fg"><label>确认管理员密码 *</label><input name="admin_pass2" type="password" required minlength="6"></div>
      </div>

      <div class="rowbtn">
        <button class="btn-main" type="submit" <?= $canInstall ? '' : 'disabled style="opacity:.5;cursor:not-allowed"' ?>>🚀 一键安装并初始化数据库</button>
      </div>
    </form>

    <script>
    function pickDb(d){
      document.getElementById('db_driver').value = d;
      document.getElementById('tab-sqlite').classList.toggle('on', d==='sqlite');
      document.getElementById('tab-mysql').classList.toggle('on', d==='mysql');
      document.getElementById('box-sqlite').classList.toggle('hide', d!=='sqlite');
      document.getElementById('box-mysql').classList.toggle('hide', d!=='mysql');
      document.getElementById('test-res').textContent = '';
    }
    async function testDb(){
      const res = document.getElementById('test-res');
      res.style.color = '#6B7280';
      res.textContent = '正在测试连接…';
      const fd = new FormData(document.getElementById('inst-form'));
      fd.set('act', 'test_db');
      try{
        const r = await fetch('install.php', {method:'POST', body:fd});
        const d = await r.json();
        res.style.color = d.ok ? '#059669' : '#DC2626';
        res.textContent = (d.ok ? '✅ ' : '❌ ') + d.msg;
      }catch(e){
        res.style.color = '#DC2626';
        res.textContent = '❌ 请求失败：' + e.message;
      }
    }
    </script>
  <?php endif; ?>
</div>
</body>
</html>
