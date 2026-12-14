<?php
declare(strict_types=1);

/**
 * qr.php — 个人/群聊二维码落地页（自动跟随后台站点名称与主题色）
 */
require __DIR__ . '/config.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$brand = site_brand();
$siteNameHtml = htmlspecialchars($brand['name'], ENT_QUOTES, 'UTF-8');
$themeColor   = htmlspecialchars($brand['theme_color'], ENT_QUOTES, 'UTF-8');

$rawAid = isset($_GET['id']) ? (string)$_GET['id'] : '';
$rawGid = isset($_GET['gid']) ? (string)$_GET['gid'] : '';
$mode = '';
$code = '';
if ($rawAid !== '') {
    $mode = 'user';
    $code = strtolower((string)preg_replace('/[^a-zA-Z0-9_\-]/', '', $rawAid));
} elseif ($rawGid !== '') {
    $mode = 'group';
    $code = strtolower((string)preg_replace('/[^a-zA-Z0-9_\-]/', '', $rawGid));
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="<?= $themeColor ?>">
<link rel="icon" href="<?= htmlspecialchars($brand['favicon'], ENT_QUOTES, 'UTF-8') ?>">
<title><?= $siteNameHtml ?> · 二维码名片</title>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
html,body{height:100%}
body{font-family:'PingFang SC','Microsoft YaHei',system-ui,sans-serif;background:linear-gradient(135deg,#0A1628 0%,#0E2440 40%,#0A1628 100%);color:#0A0D14;display:flex;align-items:center;justify-content:center;padding:calc(24px + env(safe-area-inset-top,0px)) 16px calc(24px + env(safe-area-inset-bottom,0px));-webkit-tap-highlight-color:transparent}
.card{background:rgba(255,255,255,.97);border-radius:22px;padding:36px 26px;width:min(400px,100%);text-align:center;box-shadow:0 32px 100px rgba(0,0,0,.4)}
.brand{font-size:11px;font-weight:800;color:<?= $themeColor ?>;letter-spacing:3px;margin-bottom:18px}
.logo{width:84px;height:84px;border-radius:20px;margin:0 auto 14px;background:linear-gradient(135deg,<?= $themeColor ?>,#0FE37A);display:flex;align-items:center;justify-content:center;font-size:40px;color:#fff;overflow:hidden;box-shadow:0 10px 32px rgba(7,193,96,.42)}
.logo img{width:100%;height:100%;object-fit:cover;border-radius:inherit}
h2{font-size:21px;font-weight:800;word-break:break-all}
.aid{font-size:13px;color:#6B7280;margin-top:5px;font-weight:600}
.bio{font-size:13px;color:#4B5563;margin-top:12px;line-height:1.7;white-space:pre-wrap;word-break:break-word}
.meta{font-size:11.5px;color:#9CA3AF;margin-top:12px;line-height:1.7}
.btn{display:block;width:100%;height:46px;background:linear-gradient(135deg,<?= $themeColor ?>,#06AD56);color:#fff;border:none;border-radius:12px;font-size:15px;font-weight:700;cursor:pointer;margin-top:20px;text-decoration:none;line-height:46px;font-family:inherit;box-shadow:0 5px 16px rgba(7,193,96,.3)}
.btn:active{opacity:.9}
.btn.gray{background:#D1D5DB;box-shadow:none;cursor:not-allowed}
.link{display:inline-block;margin-top:16px;font-size:12.5px;color:#6B7280;text-decoration:underline;cursor:pointer}
.ldots span{display:inline-block;width:8px;height:8px;margin:0 3px;border-radius:50%;background:<?= $themeColor ?>;animation:ld 1s infinite}
.ldots span:nth-child(2){animation-delay:.15s}
.ldots span:nth-child(3){animation-delay:.3s}
@keyframes ld{0%,80%,100%{transform:scale(.6);opacity:.4}40%{transform:scale(1);opacity:1}}
</style>
</head>
<body>
<div class="card" id="box">
  <div style="padding:30px 0"><div class="ldots"><span></span><span></span><span></span></div></div>
</div>
<script>
(function(){
'use strict';
var SITE_NAME=<?= json_encode($brand['name'], JSON_UNESCAPED_UNICODE) ?>;
var MODE=<?= json_encode($mode) ?>;
var CODE=<?= json_encode($code) ?>;
var box=document.getElementById('box');
var tok=null;
try{tok=localStorage.getItem('chat_tok');}catch(e){}
function esc(s){if(s==null)return'';return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');}
function imgSrc(u){
  u=String(u||'').trim();
  if(!u)return '';
  if(u.indexOf('upload_serve.php')>-1||u.indexOf('/')===0)return u;
  return 'api.php?route='+encodeURIComponent('/api/proxy/image?url='+encodeURIComponent(u));
}
function goLogin(){
  try{localStorage.removeItem('chat_tok');localStorage.removeItem('chat_usr');}catch(e){}
  location.replace('index.php?qr='+encodeURIComponent(CODE));
}
function api(path,opt){
  opt=opt||{};opt.headers=opt.headers||{};
  if(tok)opt.headers['Authorization']='Bearer '+tok;
  return fetch('api.php?route='+encodeURIComponent(path),opt)
    .then(function(r){return r.json().then(function(d){return{status:r.status,data:d};});});
}
function brand(){return '<div class="brand">'+esc(SITE_NAME)+'</div>';}
function invalid(msg){
  box.innerHTML=brand()+'<div class="logo">❌</div><h2>无法打开</h2><p class="meta">'+esc(msg)+'</p><a class="btn" href="index.php">打开 '+esc(SITE_NAME)+'</a>';
}
if(!MODE||!CODE){invalid('二维码链接无效或已损坏，请让对方重新出示二维码。');return;}
if(!tok){
  var _title=MODE==='group'?(esc(SITE_NAME)+' 群邀请'):(esc(SITE_NAME)+' 个人名片');
  var _tip=MODE==='group'
    ?('正在前往登录…<br>登录后即可加入群聊 @'+esc(CODE))
    :('正在前往登录…<br>登录后即可查看 @'+esc(CODE)+' 的名片并添加好友');
  box.innerHTML=brand()+'<div class="logo">💬</div><h2>'+_title+'</h2><p class="meta">'+_tip+'</p>';
  goLogin();
  return;
}
if(MODE==='user'){
  api('/api/users/search?q='+encodeURIComponent(CODE)).then(function(res){
    if(res.status===401){goLogin();return;}
    var d=res.data||{};
    if(d.error){
      if(d.error.indexOf('自己的账号')>-1){
        box.innerHTML=brand()+'<div class="logo">👤</div><h2>这是你自己的名片</h2><a class="btn" href="index.php">打开 '+esc(SITE_NAME)+'</a>';
        return;
      }
      invalid(d.error);return;
    }
    var av=d.avatar?'<img src="'+esc(imgSrc(d.avatar))+'" alt="" onerror="this.style.display=\'none\'">':'👤';
    var fs=d.friendship,btnHtml='';
    if(d.blocked){btnHtml='<button class="btn gray" disabled>已拉黑该用户</button>';}
    else if(fs&&fs.status==='accepted'){btnHtml='<a class="btn" href="index.php">去发消息</a>';}
    else if(fs&&fs.status==='pending'){btnHtml='<button class="btn gray" disabled>好友申请处理中</button>';}
    else{btnHtml='<button class="btn" id="addbtn">＋ 添加到通讯录</button>';}
    box.innerHTML=brand()
      +'<div class="logo">'+av+'</div>'
      +'<h2>'+esc(d.username||'未知用户')+'</h2>'
      +'<p class="aid">@'+esc(d.account_id||CODE)+'</p>'
      +(d.bio?'<p class="bio">'+esc(d.bio)+'</p>':'')
      +btnHtml
      +'<a class="link" href="index.php">打开 '+esc(SITE_NAME)+' →</a>';
    var ab=document.getElementById('addbtn');
    if(ab)ab.onclick=function(){
      ab.disabled=true;ab.textContent='发送中…';
      api('/api/friends/request',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({target_id:d.id})})
      .then(function(r2){
        if(r2.status===401){goLogin();return;}
        if(r2.data&&r2.data.error){ab.textContent=r2.data.error;ab.disabled=false;return;}
        ab.textContent=(r2.data&&r2.data.auto_accepted)?'已添加为好友':'好友申请已发送';
        ab.disabled=true;ab.classList.add('gray');
      })
      .catch(function(){ab.textContent='网络错误，请重试';ab.disabled=false;});
    };
  }).catch(function(){invalid('网络请求失败，请稍后重试。');});
} else {
  api('/api/groups/peek?group_id='+encodeURIComponent(CODE)).then(function(res){
    if(res.status===401){goLogin();return;}
    var d=res.data||{};
    if(d.error){invalid(d.error.indexOf('不存在')>-1?'该群不存在或已解散。':d.error);return;}
    var gname=esc(d.name||CODE);
    var gid=esc(d.group_id||CODE);
    var isMember=!!d.is_member;
    var btnHtml=isMember
      ?'<button class="btn" id="openbtn">已在该群 · 打开 '+esc(SITE_NAME)+'</button>'
      :'<button class="btn" id="joinbtn">＋ 加入群聊</button>';
    box.innerHTML=brand()
      +'<div class="logo">👥</div>'
      +'<h2>'+gname+'</h2>'
      +'<p class="aid">群ID：'+gid+'</p>'
      +'<p class="meta">邀请你加入该群聊</p>'
      +btnHtml
      +'<a class="link" href="index.php">打开 '+esc(SITE_NAME)+' →</a>';
    var jb=document.getElementById('joinbtn');
    if(jb)jb.onclick=function(){
      jb.disabled=true;jb.textContent='加入中…';
      api('/api/groups/join',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({group_id:CODE})})
      .then(function(r2){
        if(r2.status===401){goLogin();return;}
        if(r2.data&&r2.data.error){
          var msg=r2.data.error;
          if(msg.indexOf('已在该群')>-1){
            jb.textContent='你已在该群中';jb.classList.add('gray');return;
          }
          jb.textContent=msg;jb.disabled=false;return;
        }
        jb.textContent='✓ 已加入群聊';jb.classList.add('gray');
        setTimeout(function(){location.href='index.php';},900);
      })
      .catch(function(){jb.textContent='网络错误，请重试';jb.disabled=false;});
    };
    var ob=document.getElementById('openbtn');
    if(ob)ob.onclick=function(){location.href='index.php';};
  }).catch(function(){invalid('网络请求失败，请稍后重试。');});
}
})();
</script>
</body>
</html>
