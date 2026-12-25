/**
 * notice_popup.js — 公告弹窗前端渲染器
 * 依赖：api.php / config.php 的 JWT（读取 localStorage.chat_tok）
 * 由 index.php 在 app.js 之后引入（defer）
 *
 * 行为：
 *   1) 已登录 → 拉取当前用户应展示的公告
 *   2) 逐条弹出毛玻璃卡片（与 data-ui="modern" 风格一致）
 *   3) 每次弹出上报一次 view
 *   4) 点「不再提示」→ dismiss 永久关闭（后端 allow_dismiss=0 时不显示此按钮）
 *   5) 点 X 或「我知道了」→ 仅关闭本次，下次按 show_mode/show_count 决定是否再弹
 *
 * 全部逻辑包裹在 IIFE 中，不污染全局；任何异常都被静默吞掉，绝不影响主站功能。
 */
(function () {
    'use strict';

    /* 未登录直接跳过 */
    var token = null;
    try { token = localStorage.getItem('chat_tok'); } catch (e) {}
    if (!token) return;

    /* 复用 app.js 里的 API_BASE（如果有）以支持跨目录部署 */
    var API_BASE = (typeof window.API_BASE === 'string') ? window.API_BASE : '';

    var TYPE_ICON  = { info: '📢', notice: '⚠️', warning: '❗', success: '✅' };
    var TYPE_COLOR = { info: '#4F46E5', notice: '#F59E0B', warning: '#DC2626', success: '#059669' };

    function esc(s) {
        if (s == null) return '';
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function fmtDate(ts) {
        if (!ts) return '';
        try {
            return new Date(ts * 1000).toLocaleString('zh-CN', {
                year: 'numeric', month: '2-digit', day: '2-digit',
                hour: '2-digit', minute: '2-digit', hour12: false
            });
        } catch (e) { return ''; }
    }

    /* 1. 错峰拉取列表（避免启动瞬间与 /api/chats 争抢 PHP worker） */
    setTimeout(function () {
        fetch(API_BASE + 'notice.php?action=list', {
            headers: { 'Authorization': 'Bearer ' + token }
        }).then(function (r) {
            if (!r.ok) return null;
            return r.json();
        }).then(function (list) {
            if (!list || !Array.isArray(list) || !list.length) return;
            var i = 0;
            function next() {
                if (i >= list.length) return;
                var a = list[i++];
                show(a, next);
            }
            next();
        }).catch(function (e) {
            /* 静默失败：公告弹窗不应影响主功能 */
            try { console.warn('[notice] 拉取失败', e); } catch (e2) {}
        });
    }, 450);

    /* 2. 渲染单条 */
    function show(a, onClose) {
        /* 上报一次展示（后台异步，不阻塞 UI） */
        fetch(API_BASE + 'notice.php?action=view&id=' + a.id, {
            method: 'POST',
            headers: { 'Authorization': 'Bearer ' + token }
        }).catch(function () {});

        ensureStyle();

        var ov = document.createElement('div');
        ov.className = 'ann-overlay';

        var icon   = TYPE_ICON[a.type]  || TYPE_ICON.info;
        var accent = TYPE_COLOR[a.type] || TYPE_COLOR.info;
        var endTxt  = a.end_at ? ('截止 ' + fmtDate(a.end_at)) : '长期有效';
        var showTxt = a.show_mode === 'always' ? '每次访问都会提醒' : ('最多展示 ' + a.show_count + ' 次');

        var dismissBtn = a.allow_dismiss
            ? '<button class="ann-btn ann-btn-ghost" data-act="dismiss">不再提示</button>'
            : '';

        ov.innerHTML =
            '<div class="ann-card" role="dialog" aria-modal="true">' +
                '<div class="ann-head">' +
                    '<div class="ann-icon" style="background:' + accent + '1A;color:' + accent + ';border:1px solid ' + accent + '33;">' + icon + '</div>' +
                    '<div class="ann-head-info">' +
                        '<div class="ann-title">' + esc(a.title || '公告') + '</div>' +
                        '<div class="ann-meta">' + esc(showTxt) + ' · ' + esc(endTxt) + '</div>' +
                    '</div>' +
                    '<button class="ann-x" data-act="close" aria-label="关闭">✕</button>' +
                '</div>' +
                '<div class="ann-body">' + esc(a.content) + '</div>' +
                '<div class="ann-foot">' + dismissBtn +
                    '<button class="ann-btn ann-btn-main" data-act="close">我知道了</button>' +
                '</div>' +
            '</div>';

        document.body.appendChild(ov);
        requestAnimationFrame(function () { ov.classList.add('ann-on'); });

        function close(silent) {
            ov.classList.remove('ann-on');
            setTimeout(function () {
                if (ov.parentNode) ov.parentNode.removeChild(ov);
                if (!silent && onClose) onClose();
            }, 220);
        }

        ov.addEventListener('click', function (e) {
            if (e.target === ov) { close(); return; }
            var act = e.target && e.target.getAttribute && e.target.getAttribute('data-act');
            if (!act) return;
            if (act === 'close') {
                close();
            } else if (act === 'dismiss') {
                close(true);
                fetch(API_BASE + 'notice.php?action=dismiss&id=' + a.id, {
                    method: 'POST',
                    headers: { 'Authorization': 'Bearer ' + token }
                }).then(function () {
                    if (onClose) onClose();
                }).catch(function () {
                    if (onClose) onClose();
                });
            }
        });
    }

    /* 3. 注入样式（毛玻璃/液态玻璃，风格与 style.css 中 data-ui="modern" 保持一致） */
    function ensureStyle() {
        if (document.getElementById('ann-style')) return;
        var css = document.createElement('style');
        css.id = 'ann-style';
        css.textContent = [
            '.ann-overlay{position:fixed;inset:0;z-index:2147483600;display:flex;align-items:center;justify-content:center;',
            '  padding:calc(20px + env(safe-area-inset-top,0px)) 18px calc(20px + env(safe-area-inset-bottom,0px));',
            '  background:rgba(23,12,64,.42);backdrop-filter:blur(10px) saturate(150%);-webkit-backdrop-filter:blur(10px) saturate(150%);',
            '  opacity:0;transition:opacity .22s ease;font-family:"Manrope","PingFang SC","Microsoft YaHei",system-ui,sans-serif;}',
            '.ann-overlay.ann-on{opacity:1;}',
            '.ann-card{position:relative;width:100%;max-width:440px;max-height:calc(100vh - 80px);display:flex;flex-direction:column;',
            '  background:linear-gradient(160deg,rgba(255,255,255,.86),rgba(240,242,255,.70));',
            '  border:1px solid rgba(255,255,255,.85);border-radius:24px;',
            '  backdrop-filter:blur(30px) saturate(180%);-webkit-backdrop-filter:blur(30px) saturate(180%);',
            '  box-shadow:inset 0 1px 0 rgba(255,255,255,.98),inset 0 -1px 0 rgba(255,255,255,.30),0 30px 80px rgba(23,12,64,.45);',
            '  color:#150E36;transform:translateY(16px) scale(.96);opacity:0;',
            '  transition:transform .28s cubic-bezier(.175,.885,.32,1.275),opacity .22s ease;}',
            '.ann-on .ann-card{transform:translateY(0) scale(1);opacity:1;}',
            '.ann-head{display:flex;align-items:flex-start;gap:12px;padding:20px 20px 14px;}',
            '.ann-icon{width:42px;height:42px;border-radius:14px;display:flex;align-items:center;justify-content:center;',
            '  font-size:22px;flex-shrink:0;box-shadow:inset 0 1px 0 rgba(255,255,255,.9);}',
            '.ann-head-info{flex:1;min-width:0;}',
            '.ann-title{font-size:17px;font-weight:800;color:#150E36;line-height:1.35;word-break:break-word;}',
            '.ann-meta{font-size:11px;color:rgba(21,14,54,.55);margin-top:3px;font-weight:600;}',
            '.ann-x{width:30px;height:30px;border-radius:50%;border:1px solid rgba(255,255,255,.85);',
            '  background:rgba(255,255,255,.55);color:#2B1B63;font-size:13px;line-height:1;cursor:pointer;flex-shrink:0;',
            '  display:flex;align-items:center;justify-content:center;backdrop-filter:blur(14px);',
            '  box-shadow:inset 0 1px 0 rgba(255,255,255,.9);transition:transform .12s,background .15s;}',
            '.ann-x:active{transform:scale(.92);background:rgba(255,255,255,.75);}',
            '.ann-body{padding:0 22px 4px;font-size:14px;line-height:1.75;color:#150E36;',
            '  white-space:pre-wrap;word-break:break-word;overflow-y:auto;-webkit-overflow-scrolling:touch;flex:1;min-height:0;}',
            '.ann-foot{display:flex;gap:10px;padding:18px 20px 20px;}',
            '.ann-btn{flex:1;height:44px;border:none;border-radius:999px;font-size:14px;font-weight:800;cursor:pointer;',
            '  font-family:inherit;transition:transform .12s,box-shadow .2s,background .2s;}',
            '.ann-btn:active{transform:scale(.96);}',
            '.ann-btn-ghost{background:rgba(255,255,255,.55);border:1px solid rgba(255,255,255,.85);color:#2B1B63;',
            '  backdrop-filter:blur(14px);box-shadow:inset 0 1px 0 rgba(255,255,255,.9);}',
            '.ann-btn-ghost:active{background:rgba(255,255,255,.78);}',
            '.ann-btn-main{background:linear-gradient(135deg,rgba(140,120,255,.95),rgba(200,120,255,.92));color:#fff;',
            '  border:1px solid rgba(255,255,255,.55);',
            '  box-shadow:inset 0 1px 0 rgba(255,255,255,.55),inset 0 -1px 0 rgba(255,255,255,.15),0 8px 24px rgba(120,80,220,.42);',
            '  text-shadow:0 1px 2px rgba(60,20,120,.35);}',
            '.ann-btn-main:active{box-shadow:inset 0 2px 8px rgba(79,70,229,.22),0 3px 10px rgba(31,38,135,.18);}',
            '@media(max-width:400px){.ann-body{font-size:13.5px;} .ann-title{font-size:16px;}}'
        ].join('');
        document.head.appendChild(css);
    }
})();