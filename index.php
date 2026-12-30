<?php
require __DIR__ . '/config.php';
ensure_schema();
$brand  = site_brand();
$pubCfg = site_public_config();
$eh = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$assetUrl = static function (string $file): string {
    $dot = strrpos($file, '.');
    $srcPath = __DIR__ . '/' . $file;
    if ($dot !== false) {
        $min = substr($file, 0, $dot) . '.min' . substr($file, $dot);
        $minPath = __DIR__ . '/' . $min;
        if (is_file($minPath) && (!is_file($srcPath) || filemtime($minPath) >= filemtime($srcPath))) {
            return $min . '?v=' . filemtime($minPath);
        }
    }
    return $file . '?v=' . (@filemtime($srcPath) ?: time());
};
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: Wed, 11 Jan 1984 05:00:00 GMT");
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<style>html,body{background:#F0F2F5}</style>
<title><?= $eh($brand['name']) ?></title>
<script>window.__SITE_CONFIG__=<?= json_encode($pubCfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;</script>
<link rel="stylesheet" href="<?= $eh($assetUrl('style.css')) ?>">
<script>
/* 【修复】已登录用户进站时，先于首帧渲染隐藏登录页、直接显示聊天界面，
   避免每次访问都闪现登录页。注意本 <style> 必须位于 style.css 之后注入
  （同优先级下后来者生效）；而 app.js 里 showApp/doLogout 用内联样式控制显示，
   内联样式优先级更高，token 失效时仍能正常把登录页显示回来 */
(function(){
    try{
        /* 先于首帧应用 UI 风格偏好，避免刷新时闪一下默认皮肤 */
        /* 「添加到主屏幕」打开（iOS navigator.standalone / 其他 display-mode:standalone）：用于修复底部黑条 */
        if(window.navigator.standalone===true||(window.matchMedia&&matchMedia('(display-mode: standalone)').matches)){
            document.documentElement.classList.add('standalone');
            /* iOS 主屏幕启动瞬间：窗口(screen)比布局视口(innerHeight)高出一小截 → 第一帧绘制之前就按屏幕高度排版，避免先露黑条再跳变（JS 里的 PWAFit 会接管并锁定） */
            var _ih=window.innerHeight,_sh=Math.max(screen.width,screen.height);
            if(window.innerHeight>=window.innerWidth&&_sh-_ih>=8&&_sh-_ih<=120&&localStorage.getItem('ilyk_pwafit_off')!=='1'){
                document.documentElement.classList.add('pwa-fit');
                document.documentElement.style.setProperty('--app-h',_sh+'px');
            }
        }
        var _defUm=(window.__SITE_CONFIG__&&window.__SITE_CONFIG__.brand&&window.__SITE_CONFIG__.brand.default_ui_mode)||'liquid';
        var _um=localStorage.getItem('ilyk_ui_mode')||_defUm;
        if(_um==='modern'||_um==='liquid'){
            document.documentElement.setAttribute('data-ui','modern');
            if(_um==='liquid'){
                document.documentElement.classList.add('liquid');
                var _lv=localStorage.getItem('ilyk_lq_ver');
                var _lc=_lv==='lg_clear_v2'?parseFloat(localStorage.getItem('ilyk_lq_clear')):50;
                var _c=(isFinite(_lc)?Math.max(0,Math.min(100,_lc)):50)/100;
                document.documentElement.style.setProperty('--lq-clear',_c.toFixed(3));
                document.documentElement.style.setProperty('--lq-frost',(1-_c).toFixed(3));
            }
        }
        if(localStorage.getItem('ilyk_chat_blur')==='1')document.documentElement.classList.add('chat-blur');   /* 聊天页背景模糊（默认关闭） */
        if(localStorage.getItem('chat_tok') && localStorage.getItem('chat_usr')){
            var st=document.createElement('style');
            st.id='preboot-style';
            st.textContent='#auth{display:none}#app{display:flex}';
            document.head.appendChild(st);
        }
    }catch(e){}
})();
</script>
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="<?= $eh($brand['name']) ?>">
<meta name="mobile-web-app-capable" content="yes">
<meta name="theme-color" content="<?= $eh($brand['theme_color']) ?>">
<link rel="apple-touch-icon" sizes="180x180" href="<?= $eh($brand['logo']) ?>">
<link rel="icon" href="<?= $eh($brand['logo']) ?>">
<link rel="shortcut icon" href="<?= $eh($brand['favicon']) ?>">
<link rel="manifest" href="/manifest.php">
<!-- 【防卡死修复】移除静态 Google Fonts <link>：即使 media="print"，在国内被墙时仍会拖住 window.onload，
     导致浏览器地址栏进度条长期卡在「网页正在加载」。直接使用 PingFang SC / Microsoft YaHei / system-ui 系统字体栈。 -->
<!-- 【登录修复·提速修复2】marked / pinyin-pro 改为 load 之后多 CDN 依次回退 + 超时跳过，
     不拖住浏览器加载进度条，全部失败也只降级不影响主程序 -->
<script>
(function () {
  'use strict';
  var CDN_LIST = [
    'https://fastly.jsdelivr.net/npm/',
    'https://gcore.jsdelivr.net/npm/',
    'https://cdn.jsdelivr.net/npm/',
    'https://unpkg.com/'
  ];
  var LIBS = [
    { name: 'marked', path: 'marked@12/marked.min.js', check: function () { return window.marked; } },
    { name: 'pinyin', path: 'pinyin-pro@3/dist/index.min.js', check: function () { return window.pinyin; } }
  ];
  function tryLoad(lib, ci) {
    if (lib.check()) return;                 /* 已就绪 */
    if (ci >= CDN_LIST.length) return;       /* 全部 CDN 失败：静默降级，不阻塞任何功能 */
    var s = document.createElement('script');
    var finished = false;
    var timer = setTimeout(function () {     /* 5 秒连不上就换下一个 CDN，避免无限等待 */
      if (finished) return;
      finished = true;
      try { s.parentNode.removeChild(s); } catch (e) {}
      tryLoad(lib, ci + 1);
    }, 5000);
    s.onload = function () { if (finished) return; finished = true; clearTimeout(timer); afterLib(lib); };
    s.onerror = function () {
      if (finished) return;
      finished = true; clearTimeout(timer);
      try { s.parentNode.removeChild(s); } catch (e) {}
      tryLoad(lib, ci + 1);
    };
    s.src = CDN_LIST[ci] + lib.path;
    document.head.appendChild(s);
  }
  /* pinyin-pro 就绪后，若好友列表已按"无拼音"状态渲染过，重刷一次让首字母分组/拼音搜索生效 */
  function afterLib(lib) {
    try {
      if (lib.name === 'pinyin' && window.S && window.S.friends && window.S.friends.length && typeof window.renderFriends === 'function') {
        window.renderFriends();
      }
    } catch (e) {}
  }
  var started = false;
  function startLibs() {
    if (started) return;
    started = true;
    LIBS.forEach(function (lib) { tryLoad(lib, 0); });
  }
  if (document.readyState === 'complete') setTimeout(startLibs, 200);
  else {
    window.addEventListener('load', function () { setTimeout(startLibs, 200); });
    setTimeout(startLibs, 2500);
  }
})();
</script>
<script src="<?= $eh($assetUrl('app.js')) ?>" defer onerror="(function(){try{var t=document.getElementById('toast');if(t){t.textContent='脚本 app.js 加载失败：可能被浏览器拦截，请检查广告拦截/网站设定后刷新';t.classList.add('on');}}catch(e){}})()"></script>
<script src="<?= $eh($assetUrl('notice_popup.js')) ?>" defer></script>
</head>
<body>

<!-- AUTH -->
<div id="auth">
  <div class="card">
    <div class="logo-icon"><img src="<?= $eh($brand['logo']) ?>" alt="<?= $eh($brand['name']) ?>" decoding="async" onerror="this.onerror=null;this.src='<?= $eh($brand['favicon']) ?>'"></div>
    <div class="logo-title"><?= $eh($brand['name']) ?></div>
    <div class="logo-sub"><?= $eh($brand['subtitle']) ?></div>
    <div class="atabs">
      <div class="atab on" id="tab-login">登 录</div>
      <div class="atab" id="tab-reg"<?= $pubCfg['allow_register'] ? '' : ' style="display:none"' ?>>注 册</div>
    </div>
    <div id="lf" class="aform on">
      <div class="fg"><label>账号ID或邮箱</label><input id="la" type="text" placeholder="输入账号ID或邮箱" autocomplete="username"></div>
      <div class="fg"><label>密码</label><input id="lp" type="password" placeholder="输入密码" autocomplete="current-password"></div>
      <div class="fg"<?= $pubCfg['captcha_enabled'] ? '' : ' style="display:none"' ?>>
        <label>人机验证</label>
        <div class="cap-row">
          <input id="la-cap" type="text" placeholder="输入图中字符" maxlength="4" autocomplete="off" spellcheck="false">
          <img id="la-cap-img" class="cap-img" alt="加载中" title="点击刷新">
        </div>
      </div>
      <div id="le" class="ferr"></div>
  <div class="agree-row">
    <label class="agree-label">
      <input type="checkbox" id="la-agree">
      <span>我已阅读并同意 <a class="tos-link">《隐私政策与服务条款》</a></span>
    </label>
  </div>
  <button class="btn" id="btn-login">登 录</button>
    </div>
    <div id="rf" class="aform">
      <div class="fg"><label>用户名 *</label><input id="ru" type="text" placeholder="显示名称"></div>
      <div class="fg"><label>邮箱 *</label><input id="re" type="email" placeholder="your@email.com" autocomplete="email"></div>
      <div class="fg">
        <label>账号ID <span style="font-weight:500;text-transform:none;letter-spacing:0;font-size:10px">（选填，留空自动生成）</span></label>
        <input id="ri" type="text" placeholder="4-20位字母数字下划线">
        <div class="hint">注册后可在「我的 → 编辑」中修改</div>
      </div>
      <div class="fg"><label>密码 *</label><input id="rp" type="password" placeholder="至少6位" autocomplete="new-password"></div>
      <div class="fg"><label>性别</label>
        <select id="rg"><option value="male">男</option><option value="female">女</option><option value="custom">自定义</option><option value="undisclosed" selected>不愿透露</option></select>
        <input id="rg-custom" type="text" placeholder="请输入你的性别" maxlength="32" style="display:none;margin-top:8px">
      </div>
      <div class="frow">
        <div class="fg"><label>国家</label><input id="rc" type="text" placeholder="中国"></div>
        <div class="fg"><label>地区</label><input id="rr" type="text" placeholder="北京"></div>
      </div>
      <div class="fg"<?= $pubCfg['captcha_enabled'] ? '' : ' style="display:none"' ?>>
        <label>人机验证</label>
        <div class="cap-row">
          <input id="ru-cap" type="text" placeholder="输入图中字符" maxlength="4" autocomplete="off" spellcheck="false">
          <img id="ru-cap-img" class="cap-img" alt="加载中" title="点击刷新">
        </div>
      </div>
      <div id="ree" class="ferr"></div>
  <div class="agree-row">
    <label class="agree-label">
      <input type="checkbox" id="ru-agree">
      <span>我已阅读并同意 <a class="tos-link">《隐私政策与服务条款》</a></span>
    </label>
  </div>
  <button class="btn" id="btn-reg">创建账号</button>
    </div>
  </div>
</div>

<!-- APP -->
<div id="app">
  <div class="sidebar" id="sidebar">
    <div class="sb-top">
      <div class="sb-brand" title="<?= $eh($brand['name']) ?>"><div class="icon"><img src="<?= $eh($brand['logo']) ?>" alt="" decoding="async" onerror="this.onerror=null;this.src='<?= $eh($brand['favicon']) ?>'"></div><div class="bname"><?= $eh($brand['name']) ?></div></div>
      <div class="sb-me" id="sb-me-btn" title="个人中心">
        <div id="sb-av" style="width:34px;height:34px;font-size:15px;border-radius:8px;flex-shrink:0"></div>
        <div class="sb-me-txt"><div class="sn" id="sb-name">-</div><div class="ss" id="sb-id">-</div></div>
      </div>
    </div>
    <div class="sb-nav">
      <div class="ni on" id="n-chats" title="消息"><span class="ico">💬</span><span class="ni-txt">消 息</span></div>
      <div class="ni" id="n-contacts" title="通讯录"><span class="ico">👥</span><span class="ni-txt">通讯录</span><span class="badge" id="sb-badge" style="display:none">0</span></div>
      <div class="ni" id="n-moments" title="朋友圈"><span class="ico">🌐</span><span class="ni-txt">朋友圈</span></div>
      <div class="ni" id="n-me" title="我的"><span class="ico">👤</span><span class="ni-txt">我 的</span></div>
    </div>
    <div class="sb-foot">
      <button type="button" class="sb-toggle-btn" id="sb-toggle-btn" title="展开并固定侧边栏" aria-label="展开或收起侧边栏">
        <span class="ico" id="sb-toggle-ico">»</span>
        <span class="ni-txt" id="sb-toggle-txt">固定展开</span>
      </button>
    </div>
  </div>
  <div style="flex:1;display:flex;flex-direction:column;min-height:0;overflow:hidden">
    <div class="main">
      <!-- CHATS -->
      <div class="view on chat-view" id="v-chats">
        <div class="pane cl-panel" id="cl-panel">
          <div class="ph">
            <div class="ph-brand">
                <img class="ph-logo" src="<?= $eh($brand['logo']) ?>" alt="" decoding="async" onerror="this.onerror=null;this.src='<?= $eh($brand['favicon']) ?>'">
                <h2>消息</h2>
            </div>
                        <div id="top-add-wrap">
                <button id="top-add-btn" title="更多功能">＋</button>
                <div id="top-add-menu">
                    <button class="ta-item" id="ta-ai"><span class="ta-ico">🤖</span>AI 助手</button>
                    <button class="ta-item" id="ta-scan"><span class="ta-ico">📷</span>扫一扫</button>
                    <button class="ta-item" id="ta-qr"><span class="ta-ico">🎴</span>我的二维码</button>
                </div>
            </div>
            <!-- 原 AI 独立入口按钮已移除：AI 助手入口收进右上角"＋"菜单第一项 -->
          </div>
          <div class="sbar"><input class="sinput" id="csearch" placeholder="搜索"></div>
          <div class="announce-box" id="push-notice-box" style="display:none; margin:10px; padding:10px;">
            <div class="announce-icon">🔔</div>
            <div class="announce-body">
              <div class="announce-title">开启消息通知</div>
              <div class="announce-preview">关闭浏览器也能接收新消息</div>
            </div>
            <button class="bmsg" id="push-notice-btn" style="flex-shrink:0;">查 看</button>
          </div>
          <div class="clist" id="clist"><div class="ldots"><span></span><span></span><span></span></div></div>
        </div>
        <div class="cpanel hide" id="cpanel">
          <div class="cph" id="cph"><div class="icon">💬</div><p>选择联系人开始聊天</p></div>
          <div class="ach" id="ach">
            <div class="chdr">
              <button class="back-btn" id="back-btn">&#8592;</button>
              <div id="ch-av" style="width:34px;height:34px;font-size:15px;border-radius:8px;flex-shrink:0"></div>
              <div style="flex:1;min-width:0">
                <div class="chead-name" id="ch-name"></div>
                <div class="chead-sub" id="ch-sub"></div>
              </div>
              <div class="chat-acts">
                <button class="cab chat-expand-btn" id="chat-expand-btn" type="button" title="放大聊天窗口" aria-label="放大或还原聊天窗口">⛶</button>
                <button class="cab" id="chat-set-btn" title="会话设置">⚙️</button>
              </div>
            </div>
            <div class="cmsgs" id="cmsgs"></div>
<div class="quote-bar" id="quote-bar" style="display:none">
  <div class="quote-bar-body">
    <div class="quote-bar-title" id="quote-bar-title"></div>
    <div class="quote-bar-text" id="quote-bar-text"></div>
  </div>
  <button id="quote-cancel" title="取消引用">✕</button>
</div>
<div class="cinput">
              <input type="file" id="img-file" accept="image/*" multiple style="display:none">
              <button class="upbtn" id="upload-btn" title="发送图片（支持多选 / Ctrl+V 粘贴）">🖼️</button>
              <textarea class="txta" id="txta" placeholder="输入消息…" rows="1"></textarea>
              <button class="sbtn" id="send-btn">&#10148;</button>
            </div>
          </div>
        </div>
      </div>
      <!-- CONTACTS -->
      <div class="view cvw" id="v-contacts" style="display:none">
    <div class="ph" style="background:#fff;border-bottom:1px solid var(--border);flex-shrink:0"><h2>通讯录</h2></div>
    <div class="sbar"><input class="sinput" id="fsearch" placeholder="搜索好友（支持拼音 / 首字母）"></div>
  <div style="flex:1;overflow-y:auto;-webkit-overflow-scrolling:touch">
    
    <div class="addbox">
            <h3>添加联系人 / 群聊</h3>
            <div class="addtabs">
              <button class="addtab on" id="addtab-friend">添加好友</button>
              <button class="addtab" id="addtab-group">群聊</button>
            </div>
            <div class="add-pane on" id="addp-friend">
              <div class="addrow">
                <input id="suid" type="text" placeholder="输入账号ID搜索">
                <button id="search-btn">搜索</button>
              </div>
              <div class="src-card" id="src-card">
                <div id="src-av" style="width:40px;height:40px;font-size:18px;border-radius:9px;flex-shrink:0;cursor:pointer"></div>
                <div class="src-info" id="src-info-click"><div class="src-name" id="src-name"></div><div class="src-id" id="src-iid"></div></div>
                <button class="src-btn" id="src-btn">添加好友</button>
              </div>
            </div>
            <div class="add-pane" id="addp-group">
              <div class="addrow">
                <input id="sgid" type="text" placeholder="输入群聊ID加入">
                <button id="join-group-btn">加入</button>
              </div>
              <button class="add-full-btn" id="create-group-btn">➕ 创建新群聊</button>
            </div>
          </div>
          <div id="ginvite-sec" style="display:none">
            <div class="csec">群聊邀请</div>
            <div id="ginvite-list"></div>
          </div>
          <div id="req-sec" style="display:none">
            <div class="csec">好友申请</div>
            <div id="req-list"></div>
          </div>
          <div class="csec">好友列表</div>
          <div id="fri-list"><div class="ldots"><span></span><span></span><span></span></div></div>
        </div>
      </div>
      <div class="view mvw" id="v-moments" style="display:none;background:#F0F2F5;">
        <div class="ph" style="background:#fff;border-bottom:1px solid var(--border);flex-shrink:0;display:flex;justify-content:space-between;align-items:center;">
          <h2>朋友圈</h2>
          <div style="display:flex;gap:14px;align-items:center;">
            <button id="btn-cover-set" title="设置/更换背景图" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt);">🖼️</button>
            <button id="btn-open-pub" title="发布动态" style="background:none;border:none;font-size:22px;cursor:pointer;color:var(--txt);">📸</button>
          </div>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-shrink:0;background:#FFFBEA;border-bottom:1px solid #FDE68A;padding:6px 14px;font-size:11.5px;color:#92400E;">
          <span>💡</span><span>右上角两个按钮：<b>🖼️</b> 设置/更换朋友圈背景图 · <b>📸</b> 发布动态</span>
        </div>
        <div id="moments-scroll" style="flex:1;min-height:0;overflow-y:auto;-webkit-overflow-scrolling:touch;">
          <div id="moment-cover" style="display:none;position:relative;overflow:hidden;background:#E5E7EB;">
            <img id="moment-cover-img" src="" alt="" style="width:100%;height:33vh;object-fit:cover;display:block;">
            <button id="btn-cover-change" title="更换背景图" style="position:absolute;right:12px;bottom:12px;width:38px;height:38px;background:rgba(0,0,0,.45);border:none;border-radius:50%;color:#fff;font-size:17px;cursor:pointer;display:flex;align-items:center;justify-content:center;backdrop-filter:blur(4px);">🖼️</button>
            <button id="btn-cover-remove" title="移除背景图" style="position:absolute;right:12px;top:12px;width:30px;height:30px;background:rgba(0,0,0,.45);border:none;border-radius:50%;color:#fff;font-size:13px;cursor:pointer;display:flex;align-items:center;justify-content:center;backdrop-filter:blur(4px);">✕</button>
          </div>
          <div id="moments-list" style="padding-top:8px;"></div>
        </div>
        <input type="file" id="cover-file" accept="image/*" style="display:none">
      </div>
      <div class="view mvw" id="v-me" style="display:none">
        <div class="prohead">
          <div id="me-av" style="width:64px;height:64px;font-size:28px;border-radius:15px;flex-shrink:0"></div>
          <div class="pro-info"><div class="pro-name" id="me-name"></div><div class="pro-sub" id="me-sub"></div><div class="pro-bio" id="me-bio"></div></div>
          <button class="bedit" id="edit-btn">编辑</button>
        </div>
        <div class="pwa-box" id="pwa-box"><h4>📱 添加到主屏幕</h4><p>获得原生 App 体验</p><div class="pwa-steps" id="pwa-steps"></div></div>
        <a class="announce-box" id="android-app-entry" href="download/latest.apk" download="iLykChat-latest.apk" style="display:none;text-decoration:none;background:linear-gradient(135deg,#F0FDF4,#DCFCE7);border-color:#86EFAC">
          <div class="announce-icon">🤖</div>
          <div class="announce-body">
            <div class="announce-title" style="color:#166534">安装 Android 原生客户端</div>
            <div class="announce-preview" id="android-app-ver" style="color:#15803D">下载最新 APK · 液态玻璃与后台独立保活推送</div>
          </div>
          <span style="font-size:12px;font-weight:800;color:#fff;background:linear-gradient(135deg,#07C160,#05A650);padding:6px 12px;border-radius:999px;flex-shrink:0">下载</span>
        </a>
        <div class="announce-box" id="announce-box" style="display:none">
          <div class="announce-icon">📢</div>
          <div class="announce-body">
            <div class="announce-title">公告</div>
            <div class="announce-preview" id="announce-preview"></div>
          </div>
        </div>

        <div class="announce-box" id="my-moments-entry" style="background:linear-gradient(135deg,#ECFDF5,#D1FAE5);border-color:#A7F3D0">
<div class="announce-icon">🌐</div>
<div class="announce-body">
<div class="announce-title" style="color:#065F46">朋友圈</div>
<div class="announce-preview" style="color:#047857">查看我的动态 · 发布 · 置顶</div>
</div>
<span style="font-size:18px;color:#059669;font-weight:600">›</span>
</div>
<div class="announce-box" id="settings-entry" style="display:none;background:linear-gradient(135deg,#EEF2FF,#E0E7FF);border-color:#C7D2FE">
          <div class="announce-icon">⚙️</div>
          <div class="announce-body">
            <div class="announce-title" style="color:#3730A3">设置</div>
            <div class="announce-preview" style="color:#4F46E5">通知 · 修改密码 · 关于</div>
          </div>
          <span style="font-size:18px;color:#6366F1;font-weight:600">›</span>
        </div>
        <div class="slist">
          <div class="si"><span class="ico">👤</span><span class="lbl">性别</span><span class="val" id="me-gender"></span></div>
          <div class="si"><span class="ico">🌍</span><span class="lbl">国家/地区</span><span class="val" id="me-loc"></span></div>
          <div class="si"><span class="ico">📧</span><span class="lbl">邮箱</span><span class="val" id="me-email"></span></div>
          <div class="si"><span class="ico">🆔</span><span class="lbl">账号ID</span><span class="val" id="me-aid"></span></div>
          <div class="si"><span class="ico">📅</span><span class="lbl">注册时间</span><span class="val" id="me-cat"></span></div>
        </div>
        <button class="boutl" id="logout-btn">退出登录</button>
      </div>
    </div>
    <div class="mob-nav-bg"></div>
    <div class="mob-nav lggc" id="mob-nav">
      <div class="mni on" id="mn-chats"><span class="ico">💬</span><span>消息</span></div>
      <div class="mni" id="mn-contacts"><span class="ico" style="position:relative">👥<span class="mbadge" id="mn-badge" style="display:none">0</span></span><span>通讯录</span></div>
      <div class="mni" id="mn-moments"><span class="ico">🌐</span><span>朋友圈</span></div>
      <div class="mni" id="mn-me"><span class="ico">👤</span><span>我的</span></div>
    </div>
  </div>
</div>

<!-- MODALS -->
<div class="ov" id="edit-ov"><div class="modal">
  <h3>✏️ 编辑资料</h3>
  <div class="edit-av-row">
    <div id="edit-av" class="edit-av"></div>
    <div style="flex:1">
      <button class="bedit" id="edit-av-btn">更换头像</button>
      <div class="hint" style="margin-top:6px">支持 JPG/PNG，最大 32MB</div>
    </div>
    <input type="file" id="avatar-file" accept="image/*" style="display:none">
  </div>
  <div class="fg"><label>用户名</label><input id="eu" type="text"></div>
  <div class="fg"><label>账号ID</label><input id="eid" type="text" placeholder="4-20位字母数字下划线"><div class="hint">好友可通过新ID找到你，不能与他人重复</div></div>
  <div class="fg"><label>个性签名</label><textarea id="ebio" rows="4" placeholder="介绍一下自己…（支持多行）" maxlength="160"></textarea></div>
  <div class="fg"><label>性别</label>
    <select id="eg"><option value="male">男</option><option value="female">女</option><option value="custom">自定义</option><option value="undisclosed">不愿透露</option></select>
    <input id="eg-custom" type="text" placeholder="请输入你的性别" maxlength="32" style="display:none;margin-top:8px">
  </div>
  <div class="frow"><div class="fg"><label>国家</label><input id="ec" type="text"></div><div class="fg"><label>地区</label><input id="er" type="text"></div></div>
  <div class="mfoot"><button class="bcancel" id="cancel-edit">取消</button><button class="bsave" id="save-btn">保 存</button></div>
</div></div>
<div class="ov" id="profile-ov"><div class="modal" style="padding:0;overflow:hidden">
  <button class="pc-close-x" onclick="closeOv('profile-ov')">✕</button>
  <div class="pc-head">
    <div id="pcard-av" style="width:72px;height:72px;font-size:32px;border-radius:16px;flex-shrink:0"></div>
    <div class="pc-head-info">
      <div class="pc-name" id="pcard-name"></div>
      <div class="pc-id" id="pcard-id"></div>
      <div class="pc-id" id="pcard-loc"></div>
    </div>
  </div>
  <div class="pc-sec">
    <div class="pc-row"><span class="ico">✍️</span><span class="lbl">个性签名</span><span class="vl" id="pcard-bio"></span></div>
    <div class="pc-row"><span class="ico">👤</span><span class="lbl">性别</span><span class="vl" id="pcard-gender"></span></div>
    <div class="pc-row"><span class="ico">📅</span><span class="lbl">注册时间</span><span class="vl" id="pcard-reg"></span></div>
  </div>
  <div class="pc-foot">
    <button id="pcard-moments">🎞️ 朋友圈</button>
    <button class="bsave" id="pcard-action" style="display:none">添加到通讯录</button>
    <button class="bcancel" id="pcard-close">发消息</button>
  </div>
</div></div>
<div class="ov" id="cg-ov"><div class="modal">
  <h3>🏠 创建群聊</h3>
  <div class="fg"><label>群名称 *</label><input id="gname" type="text" placeholder="给群取个名字"></div>
  <div class="mfoot"><button class="bcancel" id="cg-cancel">取消</button><button class="bsave" id="cg-ok">创 建</button></div>
</div></div>
<div class="ov" id="ginfo-ov"><div class="modal" style="padding:0;overflow:hidden">
  <div class="ginfo-head">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px">
      <h3 style="margin:0;font-size:16px" id="gi-name"></h3>
      <button style="background:none;border:none;font-size:19px;cursor:pointer;color:var(--txt2)" id="ginfo-close">✕</button>
    </div>
    <div style="font-size:11.5px;color:var(--txt2);padding-bottom:12px">群ID：<span id="gi-gid" style="font-weight:700;color:var(--txt);cursor:pointer;text-decoration:underline dotted"></span></div>
  </div>
  <div class="gmem-list" id="gi-members"></div>
  <div style="padding:12px 16px;border-top:1px solid var(--border);display:flex;gap:7px;flex-wrap:wrap;background:#fff">
    <button class="gbtn" id="gi-invite-btn">邀请好友</button>
    <button class="gbtn" id="gi-pending-btn" style="display:none">待审核</button>
    <button class="gbtn red" id="gi-leave-btn">退出群聊</button>
  </div>
</div></div>
<div class="ov" id="ginv-ov"><div class="modal">
  <h3>📨 邀请好友入群</h3>
  <div style="font-size:12px;color:var(--txt2);margin-bottom:12px">好友需同意后方可入群</div>
  <div id="ginv-list" style="max-height:260px;overflow-y:auto;border:1.5px solid var(--border);border-radius:9px"></div>
  <div class="mfoot"><button class="bcancel" id="ginv-cancel">关闭</button></div>
</div></div>
<div class="ov" id="gpend-ov"><div class="modal">
  <h3>⏳ 待审核成员</h3>
  <div id="gpend-list" style="max-height:280px;overflow-y:auto"></div>
  <div class="mfoot"><button class="bcancel" id="gpend-close">关闭</button></div>
</div></div>
<div class="ov" id="gmem-ov"><div class="modal">
  <h3 id="gmem-title">成员管理</h3>
  <div id="gmem-body"></div>
  <div class="mfoot"><button class="bcancel" id="gmem-close">关闭</button></div>
</div></div>
<div class="ov" id="editmsg-ov"><div class="modal">
  <h3>✏️ 编辑消息</h3>
  <div class="fg"><textarea id="editmsg-input" rows="3" placeholder="输入新内容…" style="width:100%;border:1.5px solid var(--border);border-radius:10px;padding:9px 12px;font-size:14px;font-family:inherit;resize:none;line-height:1.5;outline:none"></textarea></div>
  <div class="mfoot"><button class="bcancel" id="editmsg-cancel">取消</button><button class="bsave" id="editmsg-save">保 存</button></div>
</div></div>
<div class="ov" id="ai-edit-ov"><div class="modal">
  <h3>✏️ 编辑并重新发送</h3>
  <div class="fg"><textarea id="ai-edit-input" rows="3" placeholder="输入新内容…" style="width:100%;border:1.5px solid var(--border);border-radius:10px;padding:9px 12px;font-size:14px;font-family:inherit;resize:none;line-height:1.5;outline:none"></textarea></div>
  <div class="hint" style="margin-top:6px">原图片附件会一并重新发送，此消息之后的回复将被重新生成。</div>
  <div class="mfoot"><button class="bcancel" id="ai-edit-cancel">取消</button><button class="bsave" id="ai-edit-save">保存并重发</button></div>
</div></div>
<div class="ov" id="cmt-ov"><div class="modal">
  <h3>💬 发表评论</h3>
  <div class="fg"><textarea id="cmt-input" rows="3" placeholder="输入评论内容..." style="width:100%;border:1.5px solid var(--border);border-radius:10px;padding:9px 12px;font-size:14px;font-family:inherit;resize:none;line-height:1.5;outline:none"></textarea></div>
  <div id="cmt-img-preview-box" style="display:none;flex-wrap:wrap;gap:8px;margin-top:10px;"></div>
  <div style="margin-top:10px;"><button class="bmsg" onclick="document.getElementById('cmt-file').click()">上传附图</button></div>
  <input type="file" id="cmt-file" accept="image/*" multiple style="display:none;">
  <div class="mfoot"><button class="bcancel" id="cmt-cancel">取消</button><button class="bsave" id="cmt-save">发 送</button></div>
</div></div>

<div class="ov" id="edit-moment-vis-ov"><div class="modal">
  <h3>修改可见范围</h3>
  <div class="fg" style="margin-top:12px;">
    <select id="edit-vis-select" style="width:100%;height:43px;border:1.5px solid var(--border);border-radius:10px;padding:0 12px;font-size:14px;background:#FAFAFA;outline:none;-webkit-appearance:none;background-image:url(&quot;data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='11' height='11' viewBox='0 0 24 24' fill='none' stroke='%236B7280' stroke-width='2.5'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E&quot;);background-repeat:no-repeat;background-position:right 12px center;padding-right:32px;">
      <option value="public">完全公开</option>
      <option value="friends">仅好友可见</option>
      <option value="partial_allow">给谁看</option>
      <option value="partial_deny">不给谁看</option>
      <option value="private">私密 (仅自己)</option>
    </select>
  </div>
  <div id="edit-vis-targets" style="display:none; margin-top:10px; background:#F8F9FA; border-radius:8px; padding:10px; max-height:150px; overflow-y:auto;"></div>
  <div class="mfoot"><button class="bcancel" onclick="closeOv('edit-moment-vis-ov')">取消</button><button class="bsave" id="save-vis-btn" onclick="saveMomentVis()">保 存</button></div>
</div></div>
<div class="ov" id="announce-ov"><div class="modal">
  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
    <h3 style="margin:0">📢 公告</h3>
    <button id="announce-close" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2);line-height:1">✕</button>
  </div>
  <div class="md-body" id="announce-content"></div>
</div></div>
<div class="ov" id="pub-moment-ov"><div class="modal" style="padding-top:16px;">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;">
    <button id="pub-cancel" style="background:none;border:none;font-size:15px;color:var(--txt2);cursor:pointer;">取消</button>
    <h3 style="margin:0;font-size:16px;">发表动态</h3>
    <button id="pub-submit" style="background:linear-gradient(135deg,#07C160,#06AD56);color:#fff;border:none;padding:5px 14px;border-radius:6px;font-weight:bold;cursor:pointer;">发表</button>
  </div>
  <textarea id="pub-text" rows="4" placeholder="说些什么......" style="width:100%;border:none;resize:none;font-size:15px;outline:none;font-family:inherit;"></textarea>
  <div id="pub-img-preview" style="display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;">
    <div id="pub-add-img" style="width:80px;height:80px;background:#F0F2F5;display:flex;align-items:center;justify-content:center;font-size:30px;color:#ccc;cursor:pointer;border-radius:8px;">+</div>
  </div>
  <div style="margin-top:12px; display:flex; align-items:center; justify-content:space-between; border-top:1px solid var(--border); padding-top:12px;">
    <span style="font-size:14px;color:var(--txt2);font-weight:600;">可见范围</span>
    <select id="pub-visibility" style="border:none; background:#F0F2F5; padding:6px 10px; border-radius:6px; font-size:13px; outline:none; color:var(--txt);">
      <option value="public">完全公开</option>
      <option value="friends" selected>仅好友可见</option>
      <option value="partial_allow">给谁看</option>
      <option value="partial_deny">不给谁看</option>
      <option value="private">私密 (仅自己)</option>
    </select>
  </div>
  <div id="pub-target-users-box" style="display:none; margin-top:10px; background:#F8F9FA; border-radius:8px; padding:10px; max-height:150px; overflow-y:auto;"></div>
  <div class="fg" style="margin-top:12px;padding-top:12px;border-top:1px solid var(--border);">
    <label style="font-size:11px;color:var(--txt2);font-weight:700;text-transform:uppercase;letter-spacing:.6px;">人机验证</label>
    <div class="cap-row">
      <input id="pub-cap" type="text" placeholder="输入图中字符" maxlength="4" autocomplete="off" spellcheck="false">
      <img id="pub-cap-img" class="cap-img" alt="加载中" title="点击刷新">
    </div>
  </div>
  <label style="display:flex;align-items:center;gap:8px;margin:12px 0 8px;font-size:13px;color:var(--txt2);cursor:pointer;">
    <input type="checkbox" id="pub-original" style="width:16px;height:16px;flex-shrink:0;accent-color:#07C160;">
    <span>上传原图（不勾选则自动压缩到 1MB 内，更快更省流量）</span>
  </label>
  <input type="file" id="pub-file" accept="image/*" multiple style="display:none;">
</div></div>
<div class="ov" id="ai-ov"><div class="modal ai-modal">
  <div class="ai-head">
    <div class="ai-title">🤖 <?= $eh($pubCfg['ai_name']) ?></div>
    <div class="ai-head-acts">
      <button id="ai-clear-btn" title="清空历史">🗑️</button>
      <button id="ai-new-btn" title="新建对话">＋</button>
      <button id="ai-close-btn" title="关闭">✕</button>
    </div>
  </div>
  <div class="ai-msgs" id="ai-msgs"></div>
  <div class="ai-img-pending" id="ai-img-pending" style="display:none"></div>
  <div class="ai-input">
    <input type="file" id="ai-img-file" accept="image/*" style="display:none">
    <button class="upbtn" id="ai-upload-btn" title="发送图片">🖼️</button>
    <textarea class="txta" id="ai-txta" placeholder="问点什么…" rows="1"></textarea>
    <button class="sbtn" id="ai-send-btn">&#10148;</button>
  </div>
  <div class="ai-tip">内容用AI生成，请注意甄别。</div>
</div></div>
<!-- 设置主入口 -->
<div class="ov" id="settings-ov"><div class="modal" style="padding:0;overflow:hidden;max-height:88vh">
  <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 18px;border-bottom:1px solid var(--border)">
    <h3 style="margin:0;font-size:17px">⚙️ 设置</h3>
    <button onclick="closeOv('settings-ov')" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2);line-height:1">✕</button>
  </div>
  <div style="padding:8px 0 12px">
    <div class="settings-item" id="settings-push-btn">
      <span class="settings-ico">🔔</span>
      <div class="settings-body"><div class="settings-title">通知设置</div><div class="settings-desc" id="settings-push-desc">检查并开启离线推送</div></div>
      <span class="settings-arrow">›</span>
    </div>
    <div class="settings-item" id="settings-pwd-btn">
      <span class="settings-ico">🔒</span>
      <div class="settings-body"><div class="settings-title">修改密码</div><div class="settings-desc">定期更换密码更安全</div></div>
      <span class="settings-arrow">›</span>
    </div>
    <div class="settings-item" id="settings-moments-btn">
    <span class="settings-ico">👁️</span>
    <div class="settings-body"><div class="settings-title">朋友圈可见设置</div><div class="settings-desc" id="settings-moments-desc">设置不让谁看 / 只让谁看我的朋友圈</div></div>
    <span class="settings-arrow">›</span>
    </div>
    <div class="settings-item" id="settings-ui-btn">
      <span class="settings-ico">🎨</span>
      <div class="settings-body"><div class="settings-title">界面风格</div><div class="settings-desc" id="settings-ui-desc">简洁 · 默认清爽风格</div></div>
      <span class="settings-arrow">›</span>
    </div>
    <div class="settings-item" id="settings-about-btn">
    <span class="settings-ico">ℹ️</span>
    <div class="settings-body"><div class="settings-title">关于 <?= $eh($brand['name']) ?></div><div class="settings-desc">版本 <?= $eh($brand['version']) ?></div></div>
    <span class="settings-arrow">›</span>
    </div>
  </div>
</div></div>

<!-- 界面风格选择 -->
<div class="ov" id="ui-mode-ov"><div class="modal">
  <h3>🎨 选择界面风格</h3>
  <div class="hint" style="margin:-6px 0 14px;line-height:1.6">切换后立即生效，并会自动记住你的选择。三种风格都保证所有文字清晰可读。</div>
  <div class="uimode-list">
    <div class="uimode-card" data-mode="simple">
      <div class="uimode-preview simple-preview"><i></i><i></i><i></i></div>
      <div class="uimode-name">简洁</div>
      <div class="uimode-desc">默认清爽风格，白底绿调，信息密度高</div>
      <div class="uimode-check">✓</div>
    </div>
    <div class="uimode-card" data-mode="modern">
      <div class="uimode-preview modern-preview"><i></i><i></i><i></i></div>
      <div class="uimode-name">新潮</div>
      <div class="uimode-desc">玻璃拟态 · 渐变炫彩，更活泼的视觉体验</div>
      <div class="uimode-check">✓</div>
    </div>
    <div class="uimode-card" data-mode="liquid" style="grid-column:1 / -1">
      <div class="uimode-preview liquid-preview"><i></i><i></i><i></i></div>
      <div class="uimode-name">液态玻璃 <span style="font-size:10px;font-weight:700;color:#07C160;border:1px solid #07C160;border-radius:6px;padding:0 5px;vertical-align:2px">WebGL</span></div>
      <div class="uimode-desc">在新潮的基础上，手机端底部导航变成会折射下方内容的液态玻璃（不支持时自动退回新潮）</div>
      <div class="uimode-check">✓</div>
    </div>
  </div>
  <div id="chatblur-row" class="ui-sw-row" style="display:none">
    <div class="ui-sw-txt"><b>聊天页背景模糊</b><span>打开好友 / 群聊天时把壁纸虚化。默认关闭（清晰壁纸）；对新潮、液态玻璃都生效</span></div>
    <label class="ui-sw"><input type="checkbox" id="chatblur-sw"><i></i></label>
  </div>
  <div id="lq-tune" style="display:none">
    <div class="lq-head"><b>液态玻璃调节</b><button type="button" id="lq-reset">恢复默认</button></div>
    <div class="lq-row"><span>折射强度</span><em id="lq-str-v">90</em></div>
    <input type="range" id="lq-str" min="0" max="180" step="1" value="90">
    <div class="lq-ends"><span>平直</span><span>强折射</span></div>
    <div class="lq-row"><span>玻璃透明度</span><em id="lq-clr-v">清润玻璃 · 50%</em></div>
    <input type="range" id="lq-clr" min="0" max="100" step="1" value="50">
    <div class="lq-ends"><span>磨砂发白</span><span>极清如水</span></div>
    <div class="ui-sw-row" style="margin:14px 0 2px">
      <div class="ui-sw-txt"><b>聊天输入框液态玻璃</b><span>输入框悬浮在消息上方，折射下面滚过的文字（不支持时自动退回普通输入框）</span></div>
      <label class="ui-sw"><input type="checkbox" id="lqin-sw" checked><i></i></label>
    </div>
  </div>
  <div style="text-align:center;margin:8px 16px 0"><button type="button" id="pwa-dbg-btn" style="border:1px solid rgba(127,127,127,.35);background:transparent;color:inherit;border-radius:999px;padding:4px 14px;font-size:12px;opacity:.75;cursor:pointer">屏幕 / 全屏诊断信息</button></div>
  <div class="mfoot"><button class="bsave" onclick="closeOv('ui-mode-ov')">完 成</button></div>
</div></div>

<!-- 通知设置 -->
<div class="ov" id="push-settings-ov"><div class="modal" style="padding:0;overflow:hidden;max-height:88vh">
  <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 18px;border-bottom:1px solid var(--border)">
    <h3 style="margin:0;font-size:17px">🔔 通知设置</h3>
    <button onclick="closeOv('push-settings-ov')" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2);line-height:1">✕</button>
  </div>
  <div id="push-status-card" style="padding:14px 18px;border-bottom:1px solid var(--border)">
    <div style="display:flex;align-items:center;gap:10px">
      <div id="push-status-dot" style="width:10px;height:10px;border-radius:50%;background:#9CA3AF;flex-shrink:0"></div>
      <div style="flex:1">
        <div id="push-status-title" style="font-size:14px;font-weight:700">检测中…</div>
        <div id="push-status-desc" style="font-size:11.5px;color:var(--txt2);margin-top:2px"></div>
      </div>
    </div>
    <button id="push-reauth-btn" class="bsave" style="width:100%;margin-top:12px;height:40px">🔄 重新授权通知</button>
  </div>
  <div style="padding:8px 0 20px">
    <div style="padding:10px 18px 6px;font-size:11px;font-weight:700;color:var(--txt2);letter-spacing:.5px">各平台开启方法（点击展开）</div>
    <div id="push-guide-list"></div>
  </div>
</div></div>

<!-- 修改密码 -->
<div class="ov" id="change-pwd-ov"><div class="modal">
  <h3>🔒 修改密码</h3>
  <div class="fg"><label>当前密码</label><input id="pwd-old" type="password" placeholder="请输入当前密码" autocomplete="current-password"></div>
  <div class="fg"><label>新密码</label><input id="pwd-new" type="password" placeholder="至少 6 位" autocomplete="new-password"></div>
  <div class="fg"><label>确认新密码</label><input id="pwd-confirm" type="password" placeholder="再次输入新密码" autocomplete="new-password"></div>
  <div id="pwd-err" class="ferr"></div>
  <div class="mfoot"><button class="bcancel" id="pwd-cancel">取消</button><button class="bsave" id="pwd-save">保存</button></div>
</div></div>

<!-- 关于 -->
<div class="ov" id="about-ov"><div class="modal" style="text-align:center">
  <div style="padding:16px 0 20px">
    <div class="logo-icon" style="margin:0 auto 14px"><img src="<?= $eh($brand['logo']) ?>" alt="<?= $eh($brand['name']) ?>" loading="lazy" decoding="async" onerror="this.onerror=null;this.src='<?= $eh($brand['favicon']) ?>'"></div>
    <div style="font-size:20px;font-weight:800"><?= $eh($brand['name']) ?></div>
    <div style="font-size:13px;color:var(--txt2);margin-top:6px;font-weight:600">版本 <?= $eh($brand['version']) ?></div>
    <div style="font-size:11.5px;color:var(--txt3);margin-top:14px;line-height:1.7">
      <?= $eh($brand['subtitle']) ?><br>
      <?= $eh($brand['footer_credit']) ?>
    </div>
  </div>
  <div class="slist" style="text-align:left;margin-top:0">
    <?php if ($brand['about_website_url'] !== '-' && $brand['about_website_label'] !== '-'): ?>
    <a class="si" href="<?= $eh($brand['about_website_url']) ?>" target="_blank" rel="noopener" style="text-decoration:none;color:inherit">
      <span class="ico">🌐</span><span class="lbl">官网</span><span class="val" style="color:var(--txt3)"><?= $eh($brand['about_website_label']) ?></span>
    </a>
    <?php endif; ?>
    <?php if ($brand['about_blog_url'] !== '-' && $brand['about_blog_label'] !== '-'): ?>
    <a class="si" href="<?= $eh($brand['about_blog_url']) ?>" target="_blank" rel="noopener" style="text-decoration:none;color:inherit">
      <span class="ico">📝</span><span class="lbl">博客</span><span class="val" style="color:var(--txt3)"><?= $eh($brand['about_blog_label']) ?></span>
    </a>
    <?php endif; ?>
    <?php if ($brand['about_contact_text'] !== '-'): ?>
    <div class="si"><span class="ico">💬</span><span class="lbl">联系</span><span class="val" style="color:var(--txt3)"><?= $eh($brand['about_contact_text']) ?></span></div>
    <?php endif; ?>
  </div>
  <div class="mfoot"><button class="bsave" onclick="closeOv('about-ov')">关闭</button></div>
</div></div>
<div class="ov" id="user-moments-ov"><div class="modal" style="padding:0;overflow:hidden;display:flex;flex-direction:column">
        <div class="um-head" style="flex-shrink:0;">
          <button class="um-back" onclick="closeOv('user-moments-ov')">‹</button>
          <div class="um-title" id="um-title"></div>
          <div style="display:flex;gap:10px;align-items:center;margin-left:auto;">
            <button id="um-cover-set" title="设置/更换背景图" style="display:none;background:none;border:none;font-size:20px;cursor:pointer;padding:0 4px;line-height:1">🖼️</button>
            <button id="um-pub-btn" title="发表动态" style="background:none;border:none;font-size:22px;cursor:pointer;padding:0 8px 0 4px;line-height:1">📸</button>
          </div>
        </div>
        <div id="um-hint" style="display:none;align-items:center;gap:8px;flex-shrink:0;background:#FFFBEA;border-bottom:1px solid #FDE68A;padding:6px 14px;font-size:11.5px;color:#92400E;">
          <span>💡</span><span><b>🖼️</b> 更换背景图（图片右下角） · <b>📸</b> 发布动态（右上角）</span>
        </div>
        <div id="um-scroll" style="flex:1;min-height:0;overflow-y:auto;-webkit-overflow-scrolling:touch;">
          <div id="um-cover" style="display:none;position:relative;overflow:hidden;background:#E5E7EB;">
            <img id="um-cover-img" src="" alt="" style="width:100%;height:28vh;object-fit:cover;display:block;">
            <button id="um-cover-change" title="更换背景图" style="display:none;position:absolute;right:12px;bottom:12px;width:38px;height:38px;background:rgba(0,0,0,.45);border:none;border-radius:50%;color:#fff;font-size:17px;cursor:pointer;display:flex;align-items:center;justify-content:center;backdrop-filter:blur(4px);">🖼️</button>
          </div>
          <div class="um-list" id="um-list" style="padding-bottom:calc(20px + var(--sab));"></div>
        </div>
      </div></div>
<div class="ov" id="pinned-moments-ov"><div class="modal" style="padding:0;overflow:hidden">
<div class="um-head">
<button class="um-back" onclick="closeOv('pinned-moments-ov')">‹</button>
<div class="um-title" id="pinned-title">📌 置顶的朋友圈</div>
</div>
<div class="um-list" id="pinned-moments-list"></div>
</div></div>
<!-- 会话设置 -->
<div class="ov" id="chat-set-ov"><div class="modal" style="padding:0;overflow:hidden">
    <div style="display:flex;align-items:center;justify-content:space-between;padding:16px 18px;border-bottom:1px solid var(--border)">
        <h3 style="margin:0;font-size:17px">⚙️ 会话设置</h3>
        <button onclick="closeOv('chat-set-ov')" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2);line-height:1">✕</button>
    </div>
    <div style="padding:8px 0 12px">
        <div class="cs-item" id="cs-pin">
            <span class="cs-ico">📍</span>
            <div class="cs-body"><div class="cs-title">置顶会话</div><div class="cs-desc">将该会话固定在消息列表顶部</div></div>
            <span class="cs-state" id="cs-pin-state">关闭</span>
        </div>
        <div class="cs-item" id="cs-mute">
            <span class="cs-ico">🔕</span>
            <div class="cs-body"><div class="cs-title">消息免打扰</div><div class="cs-desc">关闭浏览器后不再推送该会话的新消息</div></div>
            <span class="cs-state" id="cs-mute-state">关闭</span>
        </div>
        <div class="cs-item" id="cs-remark" style="display:none">
<span class="cs-ico">✏️</span>
<div class="cs-body"><div class="cs-title">修改备注</div><div class="cs-desc">给好友设置一个专属备注名</div></div>
<span style="font-size:18px;color:#9CA3AF;font-weight:600">›</span>
</div>
<div class="cs-item" id="cs-ginfo" style="display:none">
<span class="cs-ico">ℹ️</span>
<div class="cs-body"><div class="cs-title">群聊信息</div><div class="cs-desc">查看群ID、成员并管理群聊</div></div>
<span style="font-size:18px;color:#9CA3AF;font-weight:600">›</span>
</div>
<div class="cs-item" id="cs-gqr" style="display:none">
<span class="cs-ico">🎴</span>
<div class="cs-body"><div class="cs-title">群二维码</div><div class="cs-desc">生成群二维码，邀请好友扫码入群</div></div>
<span style="font-size:18px;color:#9CA3AF;font-weight:600">›</span>
</div>
    </div>
</div></div>
<div class="ov" id="remark-ov"><div class="modal">
<h3>✏️ 修改备注</h3>
<div class="fg"><input id="remark-input" type="text" maxlength="32" placeholder="输入备注名（留空则清除备注）"></div>
<div class="mfoot"><button class="bcancel" id="remark-cancel">取消</button><button class="bsave" id="remark-save">保 存</button></div>
</div></div>
<!-- 朋友圈全局可见设置 -->
<div class="ov" id="mpriv-ov"><div class="modal">
<h3>👁️ 朋友圈可见设置</h3>
<div class="hint" style="margin-bottom:12px;line-height:1.6">全局生效，优先于单条动态的可见范围：即使某条动态选了"完全公开"，<b>不让谁看</b>名单内的人也看不到你的朋友圈；<b>只让谁看</b>名单非空时，仅名单内的人（和你自己）能看到你的朋友圈。两个名单互斥，同一个人只会出现在其中一个里。</div>
<div class="addtabs">
<button class="addtab on" id="mpriv-tab-deny">🚫 不让谁看</button>
<button class="addtab" id="mpriv-tab-allow">✅ 只让谁看</button>
</div>
<div id="mpriv-list" style="border:1.5px solid var(--border);border-radius:9px;max-height:230px;overflow-y:auto;margin-top:2px"></div>
<div class="fg" style="margin-top:14px">
<label>通过账号ID添加（无需是好友）</label>
<div class="addrow">
<input id="mpriv-suid" type="text" placeholder="输入对方的账号ID">
<button id="mpriv-search-btn">搜索</button>
</div>
</div>
<div class="src-card" id="mpriv-src-card">
<div id="mpriv-src-av" style="width:36px;height:36px;font-size:16px;border-radius:8px;flex-shrink:0"></div>
<div class="src-info"><div class="src-name" id="mpriv-src-name"></div><div class="src-id" id="mpriv-src-id"></div></div>
<button class="src-btn" id="mpriv-src-add">＋ 加入名单</button>
</div>
<div class="fg" style="margin-top:10px">
<label>或从好友中快速选择</label>
<select id="mpriv-friend-sel"><option value="">从好友中选择…</option></select>
</div>
<div class="mfoot"><button class="bcancel" id="mpriv-cancel">取消</button><button class="bsave" id="mpriv-save">保 存</button></div>
</div></div>
<!-- 隐私条款弹窗 -->
  <div class="ov" id="tos-ov"><div class="modal">
    <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
      <h3 style="margin:0">📄 隐私政策与服务条款</h3>
      <button id="tos-close" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2);line-height:1">✕</button>
    </div>
    <div class="md-body" id="tos-content" style="max-height:60vh;overflow-y:auto;-webkit-overflow-scrolling:touch"></div>
  </div></div>

  <!-- 扫一扫 -->
    <div class="ov" id="scan-ov"><div class="modal">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px">
            <h3 style="margin:0">📷 扫一扫</h3>
            <button id="scan-close-btn" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2);line-height:1">✕</button>
        </div>
        <div id="scan-reader" style="width:100%;border-radius:12px;overflow:hidden;background:#0E1117;min-height:230px"></div>
        <div id="scan-tip" style="text-align:center;font-size:12.5px;color:var(--txt2);margin-top:10px;line-height:1.6">正在准备摄像头…</div>
    </div></div>
    <!-- 我的二维码 -->
    <div class="ov" id="myqr-ov"><div class="modal" style="text-align:center">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
            <h3 style="margin:0">🎴 我的二维码</h3>
            <button onclick="closeOv('myqr-ov')" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2);line-height:1">✕</button>
        </div>
        <div id="myqr-box" style="margin:4px auto 12px;padding:12px;background:#fff;border:1.5px solid var(--border);border-radius:14px;display:flex;align-items:center;justify-content:center;width:236px;min-height:236px"></div>
        <div id="myqr-name" style="font-size:16px;font-weight:800;color:var(--txt)"></div>
        <div id="myqr-id" style="font-size:12.5px;color:var(--txt2);margin-top:3px"></div>
        <div style="font-size:11.5px;color:var(--txt3);margin-top:10px;line-height:1.6"><?= $eh($brand['name']) ?> 用户扫码可直接添加你为好友<br>微信等外部扫码会打开你的名片链接</div>
        <div class="mfoot"><button class="bsave" onclick="closeOv('myqr-ov')">完 成</button></div>
    </div></div>
    <!-- 群二维码（会话设置 → 群二维码 打开） -->
    <div class="ov" id="gqr-ov"><div class="modal" style="text-align:center">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">
            <h3 style="margin:0">🎴 群二维码</h3>
            <button onclick="closeOv('gqr-ov')" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2);line-height:1">✕</button>
        </div>
        <div id="gqr-box" style="margin:4px auto 12px;padding:12px;background:#fff;border:1.5px solid var(--border);border-radius:14px;display:flex;align-items:center;justify-content:center;width:236px;min-height:236px"></div>
        <div id="gqr-name" style="font-size:16px;font-weight:800;color:var(--txt)"></div>
        <div id="gqr-gid" style="font-size:12.5px;color:var(--txt2);margin-top:3px"></div>
        <div style="font-size:14px;color:var(--g);font-weight:700;margin-top:16px;padding-top:12px;border-top:1px dashed var(--border);line-height:1.6">邀请好友扫码入群</div>
        <div class="mfoot"><button class="bsave" onclick="closeOv('gqr-ov')">完 成</button></div>
    </div></div>
    <!-- 图片上传实时进度悬浮窗 -->
    <div class="uf-wrap" id="upload-float" aria-live="polite">
      <div class="uf-card" id="uf-card">
        <div class="uf-head">
          <div class="uf-title-wrap">
            <div class="uf-ico" id="uf-ico" aria-hidden="true">
              <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
            </div>
            <div class="uf-title-col">
              <div class="uf-title" id="uf-title">正在上传图片</div>
              <div class="uf-sub" id="uf-sub">准备中…</div>
            </div>
          </div>
          <div class="uf-head-right">
            <span class="uf-overall-pct" id="uf-overall-pct">0%</span>
            <button type="button" class="uf-fold-btn" id="uf-fold-btn" title="折叠到侧边" aria-label="折叠到侧边">
              <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="13 17 18 12 13 7"/><polyline points="6 17 11 12 6 7"/></svg>
              <span>收起</span>
            </button>
            <button type="button" class="uf-close-btn" id="uf-close-btn" title="关闭" aria-label="关闭" style="display:none">✕</button>
          </div>
        </div>
        <div class="uf-warn" id="uf-warn">
          <span class="uf-warn-dot" aria-hidden="true"></span>
          <span id="uf-warn-txt">请勿刷新浏览器，请耐心等待</span>
        </div>
        <div class="uf-total-track">
          <div class="uf-total-fill" id="uf-total-fill"></div>
        </div>
        <div class="uf-list" id="uf-list"></div>
      </div>
      <button type="button" class="uf-tab" id="uf-tab" title="展开上传进度" aria-label="展开上传进度">
        <span class="uf-tab-arrow" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
        </span>
        <span class="uf-ring" aria-hidden="true">
          <svg viewBox="0 0 32 32" width="28" height="28">
            <circle class="uf-ring-bg" cx="16" cy="16" r="12.5"></circle>
            <circle class="uf-ring-fg" id="uf-ring-fg" cx="16" cy="16" r="12.5"></circle>
          </svg>
          <span class="uf-ring-ico" id="uf-ring-ico">↑</span>
        </span>
        <span class="uf-tab-txt">
          <b id="uf-tab-pct">0%</b>
          <em id="uf-tab-sub">上传中</em>
        </span>
      </button>
    </div>
    <div class="toast" id="toast"></div>
<div class="imgview-ov" id="imgview-ov">
  <img id="imgview-img" src="" alt="">
  <!-- 【修复"按钮挤在一起"】撤回按钮原本与底部"查看原图/进度条"区域重叠，
       改为固定在大图遮罩右上角（内联样式优先级最高，可靠覆盖原 CSS 定位），互不干扰 -->
  <button class="imgview-recall" id="imgview-recall" style="display:none;position:absolute;top:calc(14px + env(safe-area-inset-top,0px));right:14px;left:auto;bottom:auto;transform:none;z-index:10;">撤回图片</button>
  <!-- 【新增】左上角关闭按钮：大图占满屏幕时没有空白区域可点，提供明确的关闭入口。
       点击时 stopPropagation 避免触发遮罩自身的关闭逻辑，先 ivReset 释放原图加载（XHR/定时器/Blob）再关闭；
       与"点击空白关闭"功能共存 -->
  <button id="imgview-close" title="关闭" onclick="event.stopPropagation();ivReset();closeOv('imgview-ov');"
    style="position:absolute;top:calc(14px + env(safe-area-inset-top,0px));left:14px;width:38px;height:38px;
      background:rgba(0,0,0,.45);border:none;border-radius:50%;color:#fff;font-size:17px;line-height:1;
      cursor:pointer;display:flex;align-items:center;justify-content:center;backdrop-filter:blur(4px);
      z-index:10;flex-shrink:0;-webkit-tap-highlight-color:transparent;">✕</button>
  <div class="imgview-actions">
    <div id="imgview-progress"><div id="imgview-progress-bar"></div></div>
    <div class="imgview-btn-row">
      <button id="imgview-orig" type="button">🔍 查看原图</button>
      <button id="imgview-save" type="button">💾 保存图片</button>
    </div>
  </div>
</div>

<div class="ov" id="push-guide-ov"><div class="modal">
  <h3>开启离线通知</h3>
  <div id="push-ios-guide" style="display:none; margin-top:10px;">
    <div style="font-size:13px;color:#D32F2F;background:#FFEBEE;padding:10px;border-radius:8px;margin-bottom:15px;line-height:1.5;">
      <strong>为什么要这么做？</strong><br>
      苹果系统出于隐私保护，只有将网页添加至主屏幕，才能激活 iOS 原生的安全推送通道。这样无需去 App Store 下载 App，就能像微信一样在后台准时接收新消息提醒。
    </div>
    <div class="push-step">
      <div class="push-step-title"><span class="push-step-num">1</span>点击分享按钮</div>
      <div class="push-step-desc">第一步<br>在 Safari 浏览器底部（或 iPad 顶部），点击 "分享" 图标（带有向上箭头的方块）。</div>
    </div>
    <div class="push-step">
      <div class="push-step-title"><span class="push-step-num">2</span>添加到主屏幕</div>
      <div class="push-step-desc">第二步<br>在弹出的菜单中向下滚动，找到并点击 "添加到主屏幕"，然后点击右上角的"添加"。</div>
    </div>
    <div class="push-step">
      <div class="push-step-title"><span class="push-step-num">3</span>从桌面打开并允许</div>
      <div class="push-step-desc">第三步<br>回到手机桌面，点击刚刚生成的图标进入网站，系统会再次弹窗，此时点击 "允许通知" 即可大功告成。</div>
    </div>
  </div>
  <div id="push-other-guide" style="margin-top:10px;">
    <div style="font-size:14px;color:var(--txt);margin-bottom:15px;line-height:1.6;">
      点击下方按钮请求通知权限，请在浏览器弹出的提示中选择"<strong>允许</strong>"，即可在关闭网页后继续接收消息。
    </div>
  </div>
  <div class="mfoot">
    <button class="bcancel" onclick="closeOv('push-guide-ov')">暂不开启</button>
    <button class="bsave" id="push-enable-btn">允许通知</button>
  </div>
</div></div>

<script>
/* ============================================================
   浏览器兼容性提示（独立脚本，不依赖 app.js / 任何库，老内核可执行）
   - Chromium 内核 < 87  → 提示渲染可能异常
   - iOS < 15.4          → 提示渲染可能异常
   - iOS 15.4 ~ 16.3     → 提示无法离线推送
   - IE / 旧 Edge        → 提示不支持
   用户可选「7天内不再提示」或「知道了」永久关闭
   ============================================================ */
(function () {
  'use strict';
  try {
    var LS_OFF = 'ilyk_compat_off';       // 永久关闭标记
    var LS_SNOOZE = 'ilyk_compat_snooze'; // 7 天免打扰截止时间戳
    if (localStorage.getItem(LS_OFF) === '1') return;
    var snooze = parseInt(localStorage.getItem(LS_SNOOZE) || '0', 10);
    if (snooze && Date.now() < snooze) return;

    var ua = navigator.userAgent || '';
    if (/bot|spider|crawl|headless/i.test(ua)) return;

    var msg = '';

    /* ---- IE / 旧 Edge：完全不支持 ---- */
    if (/MSIE|Trident/.test(ua)) {
      msg = '你的浏览器（IE / 旧版 Edge）已不受支持，无法正常使用本站。请更换最新版 Chrome 或 Edge 浏览器。';
    }
    /* ---- iOS / iPadOS（含 iPad 桌面 UA 探测）---- */
    else if (/iPhone|iPod|iPad/.test(ua)
      || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)) {
      var m = ua.match(/OS (\d+)_(\d+)(?:_(\d+))?/);
      if (m) {
        var iv = parseInt(m[1], 10) * 100 + parseInt(m[2] || '0', 10); // 16_4 -> 1604
        if (iv < 1504) {
          msg = '检测到你的 iOS 系统版本较低，页面可能无法正常渲染。建议升级系统后使用 Safari，或安装最新版 Chrome。';
        } else if (iv < 1604) {
          msg = '检测到你的 iOS 版本低于 16.4：页面可正常使用，但无法接收离线消息推送。如需推送，请升级系统，并将本站「添加到主屏幕」后开启通知。';
        }
      }
    }
    /* ---- Chromium 内核（Chrome / 新 Edge / 国产套壳浏览器）---- */
    else {
      var cv = 0;
      var ed = ua.match(/Edg(?:e|A|iOS)?\/(\d+)\./);   // Edge 用自己的版本号
      var ch = ua.match(/(?:Chrome|Chromium)\/(\d+)\./); // 其它套壳读真实内核版本
      if (ed) cv = parseInt(ed[1], 10);
      else if (ch) cv = parseInt(ch[1], 10);

      if (cv && cv < 87) {
        msg = '检测到你的浏览器内核版本过低（Chromium ' + cv + '），页面可能无法正常渲染、部分功能不可用。建议升级浏览器，或换用最新版 Chrome / Edge。';
      }
      /* 可选：87 ~ 107 给个温和提示（把注释去掉即启用）
      else if (cv && cv < 108) {
        msg = '你的浏览器版本稍旧，绝大部分功能可正常使用，个别细节显示可能略有偏差，建议有空时升级浏览器。';
      }
      */
      else if (!cv) {
        /* ---- Firefox 兜底 ---- */
        var fv = parseInt((ua.match(/Firefox\/(\d+)/) || [])[1] || '0', 10);
        if (fv && fv < 63) {
          msg = '检测到你的 Firefox 版本过低，页面布局可能异常。建议升级到最新版 Firefox。';
        }
      }
    }

    if (!msg) return;

    /* ---- 注入样式 ---- */
    var css = document.createElement('style');
    css.textContent =
      '#ilyk-compat{position:fixed;top:0;left:0;right:0;z-index:2147483000;' +
      'background:linear-gradient(135deg,#FFF7E6,#FFFBEB);border-bottom:1px solid #FDE68A;' +
      'box-shadow:0 4px 16px rgba(0,0,0,.12);' +
      'font-family:system-ui,-apple-system,"PingFang SC","Microsoft YaHei",sans-serif;' +
      'color:#92400E;font-size:13px;line-height:1.5;' +
      'padding:calc(10px + env(safe-area-inset-top,0px)) 14px 10px;display:none;}' +
      '#ilyk-compat.on{display:block;}' +
      '#ilyk-compat .row{max-width:720px;margin:0 auto;display:flex;align-items:flex-start;gap:10px;}' +
      '#ilyk-compat .ico{font-size:18px;flex-shrink:0;line-height:1.3;}' +
      '#ilyk-compat .txt{flex:1;min-width:0;font-weight:600;word-break:break-word;}' +
      '#ilyk-compat .btns{display:flex;gap:8px;margin-top:8px;flex-wrap:wrap;}' +
      '#ilyk-compat button{border:none;border-radius:8px;padding:6px 14px;font-size:12.5px;' +
      'font-weight:700;cursor:pointer;font-family:inherit;}' +
      '#ilyk-compat .b7{background:#92400E;color:#fff;}' +
      '#ilyk-compat .bok{background:rgba(146,64,14,.12);color:#92400E;}' +
      '#ilyk-compat .bx{background:none;border:none;font-size:16px;color:#B45309;padding:0 2px;line-height:1.3;}';
    document.head.appendChild(css);

    /* ---- 注入 DOM ---- */
    var bar = document.createElement('div');
    bar.id = 'ilyk-compat';
    bar.innerHTML =
      '<div class="row">' +
        '<div class="ico">⚠️</div>' +
        '<div class="txt">' +
          '<span id="ilyk-compat-msg"></span>' +
          '<div class="btns">' +
            '<button class="b7" id="ilyk-compat-7d">7天内不再提示</button>' +
            '<button class="bok" id="ilyk-compat-ok">知道了</button>' +
          '</div>' +
        '</div>' +
        '<button class="bx" id="ilyk-compat-x" title="关闭">✕</button>' +
      '</div>';

    function init() {
      document.body.appendChild(bar);
      document.getElementById('ilyk-compat-msg').textContent = msg;

      document.getElementById('ilyk-compat-7d').onclick = function () {
        try { localStorage.setItem(LS_SNOOZE, String(Date.now() + 7 * 86400 * 1000)); } catch (e) {}
        bar.classList.remove('on');
      };
      document.getElementById('ilyk-compat-ok').onclick = function () {
        try { localStorage.setItem(LS_OFF, '1'); } catch (e) {}
        bar.classList.remove('on');
      };
      document.getElementById('ilyk-compat-x').onclick = function () {
        try { localStorage.setItem(LS_SNOOZE, String(Date.now() + 7 * 86400 * 1000)); } catch (e) {}
        bar.classList.remove('on');
      };

      bar.classList.add('on');
    }

    if (document.body) init();
    else document.addEventListener('DOMContentLoaded', init);
  } catch (e) { /* 任何异常都静默，绝不影响主站运行 */ }
})();
</script>
<script>
/* ============================================================
   【登录看门狗 · 修复 Via 等精简浏览器点登录毫无反应】
   app.js 末尾会设置 window.__APP_READY__ = true。
   页面加载完成后检测：若脚本没有执行完（无就绪标记）且登录按钮
   上没有任何处理函数，说明 app.js 被浏览器拦截，或缓存了与当前
   页面版本错位的旧文件导致中途报错中止（登录绑定永远不会执行）。
   处理：toast 明确提示 + 注入一个全新 URL（时间戳参数）的 app.js
   标签绕过一切缓存重新加载，自愈最常见的"缓存了旧版 app.js"问题。
   ============================================================ */
(function(){
  'use strict';
  var tried=false;
  function fix(){
    if(window.__APP_READY__)return;
    var btn=document.getElementById('btn-login');
    if(btn&&typeof btn.onclick==='function')return; /* 关键绑定已存在（脚本至少跑到过绑定），不重复执行整个脚本 */
    var t=document.getElementById('toast');
    function say(m,dur){if(t){t.textContent=m;t.classList.add('on');setTimeout(function(){t.classList.remove('on');},dur||5000);}}
    if(tried){say('脚本加载异常：请清理本站缓存（Via：设置-通用-清除数据），或检查广告拦截/网站设定',8000);return;}
    tried=true;
    say('界面脚本未就绪，正在自动修复…',4000);
    var s=document.createElement('script');
    s.src='app.js?v='+Date.now(); /* 全新 URL，绕过一切本地缓存 */
    s.onload=function(){
      if(window.__APP_READY__||(btn&&typeof btn.onclick==='function')) say('修复完成，请重新点击登录',4000);
      else say('自动修复失败：请清理浏览器缓存后重试',8000);
    };
    s.onerror=function(){say('脚本加载失败：可能被浏览器拦截，请检查 Via 的广告拦截/网站设定后刷新',8000);};
    document.head.appendChild(s);
  }
  if(document.readyState==='complete')setTimeout(fix,1200);
  else window.addEventListener('load',function(){setTimeout(fix,1200);});
})();
</script>
<script>
/* ============================================================
   安卓端 App 下载引导弹窗（仅在 Android 浏览器弹出，iOS / 桌面端完全不触发）
   - 响应式自适应布局（clamp + dvh + 内部滚动更新日志，小屏/短屏/大屏均完整展示）
   - 自动读取 download/version.txt JSON（含 mirrors），并发 CORS HEAD 测速优选最快 CDN
   - 支持手动切换线路、重新测速、以及「我的 → 安装 Android 原生客户端」点击呼出
   - 支持「3天内不再提示」与「不再提示」
   ============================================================ */
(function(){
  'use strict';
  try{
    var ua=navigator.userAgent||'';
    if(/bot|spider|crawl|headless/i.test(ua))return;
    /* 仅限 Android 设备，严格排除 iPhone / iPad / iPod / macOS / Windows / 桌面端 */
    var isAndroid=/Android/i.test(ua)&&!/iPhone|iPad|iPod|Macintosh/i.test(ua);
    if(!isAndroid)return;

    var LS_OFF='ilyk_android_app_dl_off';
    var LS_SNOOZE='ilyk_android_app_dl_snooze';
    var skipPopup=(localStorage.getItem(LS_OFF)==='1');
    var sn=parseInt(localStorage.getItem(LS_SNOOZE)||'0',10);
    if(sn&&Date.now()<sn)skipPopup=true;

    var brand=(window.__SITE_CONFIG__&&window.__SITE_CONFIG__.brand)||{};
    var siteName=brand.name||'iLykChat';
    var siteLogo=brand.logo||'logo.jpeg';
    var ORIGIN_URL='download/latest.apk';
    var GH_REPO='iLyktop/iLykChat-Releases';

    var state={
      ver:'',
      notes:'',
      originUrl:ORIGIN_URL,
      mirrors:[],
      results:[],
      selectedUrl:ORIGIN_URL,
      selectedName:'源站保底',
      probing:false,
      manualPicked:false,
      loaded:false
    };

    function escHtml(s){
      return String(s||'').replace(/[&<>"']/g,function(c){
        return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];
      });
    }

    function buildDefaultMirrors(verTag,origin){
      var ref=verTag||'main';
      var rawBase='https://raw.githubusercontent.com/'+GH_REPO+'/'+ref+'/iLykChat.apk';
      return [
        {name:'jsDelivr (Fastly)',url:'https://fastly.jsdelivr.net/gh/'+GH_REPO+'@'+ref+'/iLykChat.apk'},
        {name:'jsDelivr (Gcore)',url:'https://gcore.jsdelivr.net/gh/'+GH_REPO+'@'+ref+'/iLykChat.apk'},
        {name:'jsDelivr (CF)',url:'https://testingcf.jsdelivr.net/gh/'+GH_REPO+'@'+ref+'/iLykChat.apk'},
        {name:'jsDelivr (默认)',url:'https://cdn.jsdelivr.net/gh/'+GH_REPO+'@'+ref+'/iLykChat.apk'},
        {name:'GitHub 加速 (gh-proxy)',url:'https://gh-proxy.com/'+rawBase},
        {name:'GitHub 直连',url:rawBase},
        {name:'源站保底 (Serv00)',url:origin||ORIGIN_URL}
      ];
    }

    function dedupeMirrors(list){
      var seen={},out=[];
      for(var i=0;i<list.length;i++){
        var it=list[i];
        if(!it||!it.url||seen[it.url])continue;
        seen[it.url]=1;
        out.push({name:String(it.name||('备用线路 '+(out.length+1))),url:String(it.url)});
      }
      return out;
    }

    function showMeEntry(extraText){
      var el=document.getElementById('android-app-entry');
      if(el){
        el.style.display='flex';
        el.setAttribute('href',state.selectedUrl||ORIGIN_URL);
        if(!el.getAttribute('data-ilyk-bound')){
          el.setAttribute('data-ilyk-bound','1');
          el.addEventListener('click',function(e){
            e.preventDefault();
            openModal(true);
          });
        }
      }
      var sub=document.getElementById('android-app-ver');
      if(sub){
        var base=state.ver?('最新版本 '+state.ver):'下载最新 APK';
        sub.textContent=base+(extraText?' · '+extraText:' · 自动优选高速线路');
      }
    }

    function parseVer(raw){
      var t=(raw||'').trim();
      var res={ver:'',notes:'',originUrl:ORIGIN_URL,mirrors:[]};
      if(!t)return res;
      if(t.charAt(0)==='{'){
        try{
          var j=JSON.parse(t);
          var v=String(j.version||j.version_name||'').trim();
          if(v&&v.charAt(0)!=='v'&&v.charAt(0)!=='V')v='v'+v;
          res.ver=v;
          res.notes=String(j.notes||'').trim();
          if(j.url)res.originUrl=String(j.url).trim();
          if(Object.prototype.toString.call(j.mirrors)==='[object Array]'&&j.mirrors.length){
            var mList=[];
            for(var i=0;i<j.mirrors.length;i++){
              var m=j.mirrors[i];
              if(typeof m==='string')mList.push({name:'备用线路 '+(i+1),url:m});
              else if(m&&m.url)mList.push({name:m.name||('备用线路 '+(i+1)),url:m.url});
            }
            res.mirrors=mList;
          }
          if(!res.mirrors.length)res.mirrors=buildDefaultMirrors(v,res.originUrl);
          else{
            res.mirrors.push({name:'源站保底 (Serv00)',url:res.originUrl});
          }
          res.mirrors=dedupeMirrors(res.mirrors);
          return res;
        }catch(e){}
      }
      var lines=t.replace(/\r\n/g,'\n').split('\n').map(function(x){return x.trim();}).filter(Boolean);
      var v0=lines[0]||'';
      if(v0&&!/^\d+(\.\d+)*(-[0-9A-Za-z.-]+)?$/.test(v0.replace(/^[vV]/,'')))return res;
      if(v0&&v0.charAt(0)!=='v'&&v0.charAt(0)!=='V')v0='v'+v0;
      res.ver=v0;
      var noteLines=[];
      for(var k=1;k<lines.length;k++){
        if(/^https?:\/\/|^\//i.test(lines[k]))res.originUrl=lines[k];
        else noteLines.push(lines[k]);
      }
      res.notes=noteLines.join('\n');
      res.mirrors=dedupeMirrors(buildDefaultMirrors(v0,res.originUrl));
      return res;
    }

    function ensureStyle(){
      if(document.getElementById('ilyk-apk-style'))return;
      var css=document.createElement('style');
      css.id='ilyk-apk-style';
      css.textContent=
        '#ilyk-apk-ov{position:fixed;inset:0;z-index:2147482000;background:rgba(10,13,20,.48);'
        +'backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);'
        +'display:flex;align-items:center;justify-content:center;'
        +'padding:clamp(8px,2.5vw,18px);box-sizing:border-box;overflow:hidden;'
        +'font-family:system-ui,-apple-system,"PingFang SC","Microsoft YaHei",sans-serif;}'
        +'#ilyk-apk-card{width:min(360px,100%);max-height:calc(100vh - 20px);max-height:calc(100dvh - 20px);'
        +'display:flex;flex-direction:column;overflow:hidden;'
        +'background:rgba(255,255,255,.97);border:1px solid rgba(255,255,255,.92);'
        +'border-radius:clamp(16px,4vw,22px);'
        +'padding:clamp(12px,2.8vh,20px) clamp(12px,3.8vw,18px) clamp(10px,2.2vh,16px);'
        +'box-shadow:0 20px 50px rgba(15,23,42,.24);text-align:center;color:#0A0D14;'
        +'position:relative;box-sizing:border-box;}'
        +'#ilyk-apk-x{position:absolute;top:10px;right:10px;width:28px;height:28px;border:none;'
        +'border-radius:50%;background:rgba(15,23,42,.06);color:#6B7280;font-size:14px;cursor:pointer;line-height:1;}'
        +'#ilyk-apk-head{flex-shrink:0;}'
        +'#ilyk-apk-logo{width:clamp(38px,8.5vh,54px);height:clamp(38px,8.5vh,54px);border-radius:13px;'
        +'object-fit:cover;box-shadow:0 6px 16px rgba(7,193,96,.22);margin:0 auto clamp(6px,1.4vh,10px);display:block;}'
        +'#ilyk-apk-title{font-size:clamp(14.5px,3.8vw,17px);font-weight:800;margin:0 0 5px;color:#0A0D14;padding:0 24px;}'
        +'#ilyk-apk-ver{display:inline-block;font-size:clamp(10.5px,2.8vw,11.5px);font-weight:700;color:#059669;'
        +'background:rgba(7,193,96,.12);padding:2px 10px;border-radius:999px;margin-bottom:clamp(7px,1.6vh,11px);}'
        +'#ilyk-apk-desc{flex:1 1 auto;min-height:42px;max-height:clamp(68px,26vh,175px);'
        +'overflow-y:auto;-webkit-overflow-scrolling:touch;text-align:left;'
        +'background:#F5F7FA;border:1px solid #EAECEF;border-radius:12px;padding:8px 11px;'
        +'font-size:clamp(11.5px,3vw,12.5px);line-height:1.55;color:#374151;'
        +'margin:0 0 clamp(8px,1.8vh,11px);white-space:pre-line;word-break:break-word;}'
        +'#ilyk-apk-route-bar{flex-shrink:0;text-align:left;margin-bottom:clamp(8px,1.8vh,10px);}'
        +'#ilyk-apk-route-top{display:flex;align-items:center;justify-content:space-between;gap:6px;margin-bottom:5px;}'
        +'#ilyk-apk-route-status{font-size:11px;font-weight:700;color:#0369A1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}'
        +'#ilyk-apk-retest{flex-shrink:0;border:none;background:rgba(14,165,233,.12);color:#0284C7;'
        +'border-radius:999px;font-size:10.5px;font-weight:700;padding:2px 8px;cursor:pointer;}'
        +'#ilyk-apk-retest:disabled{opacity:.55;cursor:default;}'
        +'#ilyk-apk-chips{display:flex;gap:6px;overflow-x:auto;-webkit-overflow-scrolling:touch;padding-bottom:2px;scrollbar-width:none;}'
        +'#ilyk-apk-chips::-webkit-scrollbar{display:none;}'
        +'.ilyk-chip{flex-shrink:0;border:1px solid #E2E8F0;background:#F8FAFC;color:#334155;'
        +'border-radius:999px;padding:3px 9px;font-size:10.5px;font-weight:700;cursor:pointer;white-space:nowrap;}'
        +'.ilyk-chip.ok{border-color:rgba(14,165,233,.35);background:rgba(14,165,233,.08);color:#0369A1;}'
        +'.ilyk-chip.on{border-color:#07C160;background:#07C160;color:#fff;}'
        +'.ilyk-chip.err{border-color:#FECACA;background:#FEF2F2;color:#B91C1C;opacity:.78;}'
        +'#ilyk-apk-foot{flex-shrink:0;}'
        +'#ilyk-apk-go{display:block;width:100%;box-sizing:border-box;text-decoration:none;'
        +'background:linear-gradient(135deg,#07C160,#05A650);color:#fff;'
        +'font-size:clamp(13px,3.5vw,14.5px);font-weight:800;'
        +'padding:clamp(9px,2vh,12px) 14px;border-radius:12px;'
        +'box-shadow:0 8px 20px rgba(7,193,96,.26);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}'
        +'#ilyk-apk-sub{display:flex;justify-content:center;gap:14px;margin-top:clamp(6px,1.4vh,10px);}'
        +'#ilyk-apk-sub button{background:none;border:none;font-size:12px;color:#6B7280;cursor:pointer;padding:3px 6px;}'
        +'@media(max-height:540px){#ilyk-apk-logo{display:none;}#ilyk-apk-desc{max-height:92px;}}';
      document.head.appendChild(css);
    }

    function updateModalRouteUI(){
      var go=document.getElementById('ilyk-apk-go');
      var stEl=document.getElementById('ilyk-apk-route-status');
      var rtBtn=document.getElementById('ilyk-apk-retest');
      var chips=document.getElementById('ilyk-apk-chips');
      if(go){
        go.setAttribute('href',state.selectedUrl||ORIGIN_URL);
        var label='立即下载 APK';
        if(state.selectedName&&state.selectedName!=='源站保底'){
          label='下载 APK（'+state.selectedName+'）';
        }
        go.textContent=label;
      }
      if(rtBtn){
        rtBtn.disabled=state.probing;
        rtBtn.textContent=state.probing?'测速中…':'🔄 重测';
      }
      if(stEl){
        if(state.probing){
          stEl.style.color='#0369A1';
          stEl.textContent='正在并发测速 '+state.mirrors.length+' 条下载线路…';
        }else if(state.results.length){
          var picked=null;
          for(var i=0;i<state.results.length;i++){
            if(state.results[i].mirror.url===state.selectedUrl){picked=state.results[i];break;}
          }
          if(picked&&picked.ok){
            stEl.style.color='#059669';
            stEl.textContent='⚡ '+(state.manualPicked?'已选线路：':'已自动优选：')+picked.mirror.name+' · '+picked.ms+'ms';
          }else{
            stEl.style.color='#D97706';
            stEl.textContent='当前线路：'+state.selectedName;
          }
        }else{
          stEl.style.color='#6B7280';
          stEl.textContent='已准备 '+state.mirrors.length+' 条备用下载线路';
        }
      }
      if(chips){
        var list=state.results.length?state.results:state.mirrors.map(function(m){return {mirror:m,pending:true};});
        var html='';
        for(var j=0;j<list.length;j++){
          var item=list[j];
          var cls='ilyk-chip';
          var txt=item.mirror.name;
          if(item.pending){
            txt+=' …';
          }else if(item.ok){
            cls+=' ok';
            txt+=' '+item.ms+'ms';
          }else{
            cls+=' err';
            txt+=' '+(item.err||'不可用');
          }
          if(item.mirror.url===state.selectedUrl)cls+=' on';
          html+='<button type="button" class="'+cls+'" data-idx="'+j+'">'+escHtml(txt)+'</button>';
        }
        chips.innerHTML=html;
        var btns=chips.querySelectorAll('.ilyk-chip');
        for(var b=0;b<btns.length;b++){
          btns[b].addEventListener('click',function(){
            var idx=parseInt(this.getAttribute('data-idx'),10);
            var arr=state.results.length?state.results:state.mirrors.map(function(m){return {mirror:m};});
            var chosen=arr[idx];
            if(!chosen)return;
            state.manualPicked=true;
            state.selectedUrl=chosen.mirror.url;
            state.selectedName=chosen.mirror.name;
            showMeEntry('线路：'+state.selectedName);
            updateModalRouteUI();
          });
        }
      }
    }

    function probeSingleWeb(mirror){
      return new Promise(function(resolve){
        if(typeof fetch!=='function'){
          resolve({mirror:mirror,ok:false,ms:9999,err:'不支持'});
          return;
        }
        var t0=Date.now();
        var done=false;
        var ctrl=(typeof AbortController==='function')?new AbortController():null;
        var timer=setTimeout(function(){
          if(done)return;
          done=true;
          if(ctrl){try{ctrl.abort();}catch(e){}}
          resolve({mirror:mirror,ok:false,ms:Date.now()-t0,err:'超时'});
        },3500);
        var opts={method:'HEAD',mode:'cors',cache:'no-store'};
        if(ctrl)opts.signal=ctrl.signal;
        fetch(mirror.url,opts).then(function(resp){
          if(done)return;
          done=true;
          clearTimeout(timer);
          var ms=Math.max(1,Date.now()-t0);
          if(!resp.ok){
            resolve({mirror:mirror,ok:false,ms:ms,err:'HTTP '+resp.status});
            return;
          }
          var ct=(resp.headers&&resp.headers.get('content-type'))||'';
          if(/text\/html/i.test(ct)){
            resolve({mirror:mirror,ok:false,ms:ms,err:'非APK'});
            return;
          }
          var cl=resp.headers?parseInt(resp.headers.get('content-length')||'0',10):0;
          if(cl>0&&cl<100000){
            resolve({mirror:mirror,ok:false,ms:ms,err:'异常包'});
            return;
          }
          resolve({mirror:mirror,ok:true,ms:ms,err:''});
        }).catch(function(){
          if(done)return;
          done=true;
          clearTimeout(timer);
          resolve({mirror:mirror,ok:false,ms:Math.max(1,Date.now()-t0),err:'不可达'});
        });
      });
    }

    function probeMirrorsWeb(forceReset){
      if(state.probing||!state.mirrors.length)return;
      if(forceReset)state.manualPicked=false;
      state.probing=true;
      updateModalRouteUI();
      var tasks=[];
      for(var i=0;i<state.mirrors.length;i++){
        tasks.push(probeSingleWeb(state.mirrors[i]));
      }
      Promise.all(tasks).then(function(arr){
        arr.sort(function(a,b){
          if(a.ok!==b.ok)return a.ok?-1:1;
          return a.ms-b.ms;
        });
        state.results=arr;
        state.probing=false;
        var best=null;
        for(var k=0;k<arr.length;k++){
          if(arr[k].ok){best=arr[k];break;}
        }
        if(best&&!state.manualPicked){
          state.selectedUrl=best.mirror.url;
          state.selectedName=best.mirror.name;
          showMeEntry(best.mirror.name+' '+best.ms+'ms');
        }else if(!best&&!state.manualPicked){
          state.selectedUrl=state.originUrl||ORIGIN_URL;
          state.selectedName='源站保底 (Serv00)';
          showMeEntry('源站下载');
        }
        updateModalRouteUI();
      }).catch(function(){
        state.probing=false;
        updateModalRouteUI();
      });
    }

    function openModal(forceOpen){
      showMeEntry('');
      if(!forceOpen&&skipPopup)return;
      if(document.getElementById('ilyk-apk-ov')){
        updateModalRouteUI();
        return;
      }
      ensureStyle();
      var ov=document.createElement('div');
      ov.id='ilyk-apk-ov';
      var verLabel=state.ver?('最新版本 '+escHtml(state.ver)):'原生 Android 客户端';
      var descText=state.notes?escHtml(state.notes):'原生液态玻璃界面 · 后台独立保活推送\n聊天记录极速缓存 · 应用内多线路自动更新';
      ov.innerHTML=
        '<div id="ilyk-apk-card">'
        +'<button id="ilyk-apk-x" type="button" aria-label="关闭">✕</button>'
        +'<div id="ilyk-apk-head">'
        +'<img id="ilyk-apk-logo" src="'+escHtml(siteLogo)+'" alt="App Logo">'
        +'<div id="ilyk-apk-title">下载 '+escHtml(siteName)+' 安卓客户端</div>'
        +'<div id="ilyk-apk-ver">'+verLabel+'</div>'
        +'</div>'
        +'<div id="ilyk-apk-desc">'+descText+'</div>'
        +'<div id="ilyk-apk-route-bar">'
        +'<div id="ilyk-apk-route-top">'
        +'<span id="ilyk-apk-route-status">准备测速下载线路…</span>'
        +'<button id="ilyk-apk-retest" type="button">🔄 重测</button>'
        +'</div>'
        +'<div id="ilyk-apk-chips"></div>'
        +'</div>'
        +'<div id="ilyk-apk-foot">'
        +'<a id="ilyk-apk-go" href="'+escHtml(state.selectedUrl)+'" download="iLykChat-latest.apk">立即下载安装 APK</a>'
        +'<div id="ilyk-apk-sub">'
        +'<button id="ilyk-apk-3d" type="button">3天内不再提示</button>'
        +'<button id="ilyk-apk-off" type="button">不再提示</button>'
        +'</div>'
        +'</div>'
        +'</div>';
      document.body.appendChild(ov);

      function close(){if(ov&&ov.parentNode)ov.parentNode.removeChild(ov);}
      ov.addEventListener('click',function(e){if(e.target===ov)close();});
      var bx=document.getElementById('ilyk-apk-x'); if(bx)bx.onclick=close;
      var rt=document.getElementById('ilyk-apk-retest'); if(rt)rt.onclick=function(){probeMirrorsWeb(true);};
      var b3=document.getElementById('ilyk-apk-3d');
      if(b3)b3.onclick=function(){try{localStorage.setItem(LS_SNOOZE,String(Date.now()+3*86400000));}catch(e){}close();};
      var bo=document.getElementById('ilyk-apk-off');
      if(bo)bo.onclick=function(){try{localStorage.setItem(LS_OFF,'1');}catch(e){}close();};

      updateModalRouteUI();
      if(!state.results.length&&!state.probing){
        probeMirrorsWeb(false);
      }
    }

    function applyParsed(p){
      state.loaded=true;
      state.ver=p.ver||'';
      state.notes=p.notes||'';
      state.originUrl=p.originUrl||ORIGIN_URL;
      state.mirrors=(p.mirrors&&p.mirrors.length)?p.mirrors:dedupeMirrors(buildDefaultMirrors(p.ver,state.originUrl));
      state.selectedUrl=state.mirrors[0]?state.mirrors[0].url:state.originUrl;
      state.selectedName=state.mirrors[0]?state.mirrors[0].name:'源站保底 (Serv00)';
      showMeEntry('');
      openModal(false);
    }

    function boot(){
      state.mirrors=dedupeMirrors(buildDefaultMirrors('',ORIGIN_URL));
      showMeEntry('');
      var ts='?t='+Date.now();
      var done=false;
      function finish(p){if(done)return;done=true;applyParsed(p);}
      if(typeof fetch==='function'){
        fetch('download/version.txt'+ts,{cache:'no-store'})
          .then(function(r){return r.ok?r.text():fetch('version.txt'+ts,{cache:'no-store'}).then(function(r2){return r2.ok?r2.text():'';});})
          .then(function(txt){finish(parseVer(txt));})
          .catch(function(){finish({ver:'',notes:'',originUrl:ORIGIN_URL,mirrors:buildDefaultMirrors('',ORIGIN_URL)});});
        setTimeout(function(){finish({ver:'',notes:'',originUrl:ORIGIN_URL,mirrors:buildDefaultMirrors('',ORIGIN_URL)});},1800);
      }else{
        finish({ver:'',notes:'',originUrl:ORIGIN_URL,mirrors:buildDefaultMirrors('',ORIGIN_URL)});
      }
    }

    if(document.readyState==='complete')setTimeout(boot,700);
    else window.addEventListener('load',function(){setTimeout(boot,700);});
  }catch(e){}
})();
</script>
</body>
</html>