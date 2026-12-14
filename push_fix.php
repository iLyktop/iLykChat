<?php
declare(strict_types=1);

/**
 * push_fix.php — 离线推送一键诊断与测试（动态读取站点 VAPID 配置，兼容 SQLite/MySQL）
 */
require __DIR__ . '/config.php';
ensure_schema();

$brand        = site_brand();
$vapidPublic  = trim(site_setting('vapid_public_key'));
$vapidPrivate = trim(site_setting('vapid_private_key'));
$vapidSubject = trim(site_setting('vapid_subject', 'mailto:admin@example.com'));

if (($_GET['action'] ?? '') === 'subs') {
    header('Content-Type: application/json; charset=utf-8');
    $uid = current_uid();
    if (!$uid) { echo json_encode(['error' => '未登录'], JSON_UNESCAPED_UNICODE); exit; }
    $st = db()->prepare('SELECT id, SUBSTR(endpoint, 1, 60) AS ep, created_at FROM push_subscriptions WHERE user_id=? ORDER BY id DESC');
    $st->execute([$uid]);
    echo json_encode($st->fetchAll(), JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_GET['action'] ?? '') === 'test') {
    header('Content-Type: application/json; charset=utf-8');
    $uid = current_uid();
    if (!$uid) { echo json_encode(['error' => '未登录'], JSON_UNESCAPED_UNICODE); exit; }
    if (!site_setting_bool('push_enabled', true) || $vapidPublic === '' || $vapidPrivate === '') {
        echo json_encode(['error' => '站点尚未开启或配置 VAPID 推送密钥'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        echo json_encode(['error' => '服务端缺少 vendor/autoload.php（请运行 composer install）'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    require_once $autoload;

    $st = db()->prepare('SELECT endpoint,p256dh,auth FROM push_subscriptions WHERE user_id=? LIMIT 5');
    $st->execute([$uid]);
    $subs = $st->fetchAll();
    if (!$subs) { echo json_encode(['error' => '该用户无订阅'], JSON_UNESCAPED_UNICODE); exit; }

    $wp = new \Minishlink\WebPush\WebPush(['VAPID' => [
        'subject'    => $vapidSubject,
        'publicKey'  => $vapidPublic,
        'privateKey' => $vapidPrivate,
    ]]);
    $payload = json_encode([
        'title' => $brand['name'] . ' 测试推送',
        'body'  => '推送通道正常 ' . date('H:i:s'),
        'icon'  => $brand['logo'],
        'url'   => '/',
    ], JSON_UNESCAPED_UNICODE);
    foreach ($subs as $s) {
        $wp->queueNotification(\Minishlink\WebPush\Subscription::create([
            'endpoint'  => $s['endpoint'],
            'publicKey' => $s['p256dh'],
            'authToken' => $s['auth'],
        ]), $payload);
    }
    $out = [];
    foreach ($wp->flush() as $r) {
        $out[] = [
            'ok'     => $r->isSuccess(),
            'status' => $r->getResponse() ? $r->getResponse()->getStatusCode() : null,
            'reason' => $r->getReason(),
        ];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

$siteName = htmlspecialchars($brand['name'], ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>推送修复 - <?= $siteName ?></title>
<style>
body{font-family:sans-serif;background:#111;color:#eee;padding:10px;font-size:16px;margin:0}
h2{font-size:18px;margin:8px 0}
button{display:block;width:100%;padding:16px;margin:8px 0;font-size:17px;font-weight:bold;border:none;border-radius:12px;background:#07C160;color:#fff;cursor:pointer}
button.sec{background:#333}
#log{background:#000;padding:10px;border-radius:8px;margin-top:10px;font-family:monospace;font-size:12px;white-space:pre-wrap;max-height:55vh;overflow-y:auto;line-height:1.4}
.ok{color:#0FE37A}.err{color:#ff6b6b}
</style></head><body>
<h2><?= $siteName ?> · 推送一键修复</h2>
<button id="go">▶ 一键诊断并修复</button>
<button class="sec" id="test">📨 发送测试推送</button>
<div id="log">点上面按钮开始…</div>
<script>
const VAPID=<?= json_encode($vapidPublic) ?>;
const SITE_NAME=<?= json_encode($brand['name'], JSON_UNESCAPED_UNICODE) ?>;
const el=document.getElementById('log');
function add(m,c){const d=document.createElement('div');if(c)d.className=c;d.textContent=m;el.appendChild(d);el.scrollTop=el.scrollHeight;}
document.getElementById('go').onclick=async()=>{
  el.innerHTML='';
  add('=== 开始 ===');
  if(!VAPID){add('站点尚未配置 VAPID 公钥，请联系管理员在后台开启离线推送','err');return;}
  const tok=localStorage.getItem('chat_tok');
  add('Token: '+(tok?'有':'无'),tok?'ok':'err');
  if(!tok){add('请先登录 '+SITE_NAME,'err');return;}
  add('权限: '+Notification.permission);
  if(Notification.permission!=='granted'){
    add('请求权限…');
    const p=await Notification.requestPermission();
    add('返回: '+p,p==='granted'?'ok':'err');
    if(p!=='granted')return;
  }
  add('注册 SW…');
  let reg;
  try{reg=await navigator.serviceWorker.register('/sw.js?v='+Date.now());await reg.update();add('SW OK','ok');}
  catch(e){add('SW 失败: '+e.message,'err');return;}
  let sub=await reg.pushManager.getSubscription();
  if(sub){add('取消旧订阅…');await sub.unsubscribe();}
  const pad='='.repeat((4-VAPID.length%4)%4);
  const b64=(VAPID+pad).replace(/-/g,'+').replace(/_/g,'/');
  const bin=atob(b64),key=new Uint8Array(bin.length);
  for(let i=0;i<bin.length;i++)key[i]=bin.charCodeAt(i);
  add('订阅中…');
  try{sub=await reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:key});add('订阅成功','ok');}
  catch(e){add('订阅失败: '+e.message,'err');return;}
  add('上报服务端…');
  const r=await fetch('/api.php?route='+encodeURIComponent('/api/push/subscribe'),{
    method:'POST',
    headers:{'Content-Type':'application/json','Authorization':'Bearer '+tok},
    body:JSON.stringify(sub.toJSON())
  });
  const rt=await r.text();
  add('上报: '+rt,rt.includes('ok')?'ok':'err');
  add('查服务端记录…');
  const r2=await fetch('/push_fix.php?action=subs',{headers:{'Authorization':'Bearer '+tok}});
  add('记录: '+await r2.text());
  add('=== 完成，点下面「发送测试推送」 ===','ok');
};
document.getElementById('test').onclick=async()=>{
  const tok=localStorage.getItem('chat_tok');
  if(!tok){add('未登录','err');return;}
  add('发送测试推送…');
  const r=await fetch('/push_fix.php?action=test',{method:'POST',headers:{'Authorization':'Bearer '+tok}});
  add('结果: '+await r.text());
};
</script></body></html>
