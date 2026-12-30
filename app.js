/* ====== 后端地址配置：PHP 部署目录（跨域时填完整域名，如 'https://api.example.com/'） ====== */
var API_BASE='';            // 例如 '' 表示与本页面同目录
var SSE_BASE=API_BASE;
function apiUrl(path){
  var qi=path.indexOf('?');
  if(qi>=0){return API_BASE+'api.php?route='+encodeURIComponent(path.slice(0,qi))+'&'+path.slice(qi+1);}
  return API_BASE+'api.php?route='+encodeURIComponent(path);
}

var GL={male:'👨',female:'👩',custom:'🧑',undisclosed:'👤'};
var GC={male:'#3B82F6',female:'#EC4899',custom:'#8B5CF6',undisclosed:'#6B7280'};
var GL2={male:'男',female:'女',custom:'自定义',undisclosed:'不愿透露'};
var RL={owner:'群主',admin:'管理员',member:'成员'};
var RC={owner:'r-owner',admin:'r-admin',member:'r-member'};
var S={user:null,token:null,tab:'chats',chats:[],friends:[],reqs:[],ginvites:[],cur:null,isGroup:false,ginfo:null,msgs:[],pg:1,more:false,lastId:0,lastEventId:0,srch:null,es:null,pcUser:null,atab:'friend',_editAvatar:''};
/* ============================================================
   【提速优化】本地缓存 + 分页加载 + 图片占位
   1. 会话/好友/朋友圈首屏数据写入 localStorage：下次打开先渲染缓存（秒开），再后台静默刷新
   2. 好友/会话多于 10 个时分页渲染 + "加载更多"，不再一次性全量渲染卡顿
   3. 聊天消息按会话缓存最近 60 条：弱网/断网再次打开也能秒出历史消息
   4. 图片未加载完成时显示优雅的加载占位动画，加载完成自动替换
   ============================================================ */
var CACHE={
  get:function(k){try{var v=localStorage.getItem('ilyk_cc_'+k);return v?JSON.parse(v):null;}catch(e){return null;}},
  set:function(k,v){try{localStorage.setItem('ilyk_cc_'+k,JSON.stringify(v));}catch(e){}},
  del:function(k){try{localStorage.removeItem('ilyk_cc_'+k);}catch(e){}},
  clearAll:function(){
    try{
      var ks=[];
      for(var i=0;i<localStorage.length;i++){var k=localStorage.key(i);if(k&&k.indexOf('ilyk_cc_')===0)ks.push(k);}
      ks.forEach(function(k){localStorage.removeItem(k);});
    }catch(e){}
  }
};
var SHOW_N={chats:10,friends:10,step:20};
var _lastChatsFetch=0,_lastFriendsFetch=0,_lcTimer=0;
/* 图片加载占位图（内联 SVG 旋转动画，零额外请求） */
var IMG_PH="data:image/svg+xml;charset=utf-8,"+encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="120" height="120"><rect width="120" height="120" rx="12" fill="#F0F2F5"/><circle cx="60" cy="60" r="16" fill="none" stroke="#07C160" stroke-width="4" stroke-dasharray="70 40" stroke-linecap="round"><animateTransform attributeName="transform" type="rotate" from="0 60 60" to="360 60 60" dur="0.9s" repeatCount="indefinite"/></circle></svg>');
function phErr(img){img.onerror=null;img.src=IMG_PH;}
function phImg(src,style,extra){
  return '<img class="ph-img" src="'+esc(src)+'" loading="lazy" decoding="async"'+(style?' style="'+style+'"':'')+(extra?' '+extra:'')+' onerror="phErr(this)" onload="this.classList.add(\'ok\')">';
}
function chatCacheKey(){return S.isGroup?('msgs_g'+S.cur.gid):('msgs_p'+S.cur.id);}
/* 切换会话时的加载动画：立即清掉上一个会话的内容，防止用户看到旧对话 */
function showMsgLoading(){
  var box=document.getElementById('cmsgs');
  if(box)box.innerHTML='<div class="msgs-loading"><div class="ldots"><span></span><span></span><span></span></div><p style="font-size:12px;color:var(--txt2)">消息加载中…</p></div>';
}

/* ===== 性别工具：支持自定义文本 =====
   gender 字段可能是 male/female/undisclosed/custom，或用户自定义的任意文本 */
function gEmoji(g){if(!g)return'👤';return GL[g]||GL.custom;}
function gColor(g){if(!g)return'#6B7280';return GC[g]||GC.custom;}
function gLabel(g){if(!g)return'未知';return GL2[g]||g;}
function readGender(selId,inpId){
  var g=document.getElementById(selId).value;
  if(g==='custom'){var t=(document.getElementById(inpId).value||'').trim();return t||'custom';}
  return g;
}
/* 校验：选了"自定义"但没填文本时返回 false */
function genderInputValid(selId,inpId){
  var sel=document.getElementById(selId);
  if(sel.value!=='custom')return true;
  return (document.getElementById(inpId).value||'').trim()!=='';
}
function setGenderField(selId,inpId,g){
  var sel=document.getElementById(selId),inp=document.getElementById(inpId);
  var known=['male','female','undisclosed'];
  if(g&&g!=='custom'&&known.indexOf(g)<0){sel.value='custom';inp.value=g;inp.style.display='';}
  else if(g==='custom'){sel.value='custom';inp.value='';inp.style.display='';}
  else{sel.value=g||'undisclosed';inp.value='';inp.style.display='none';}
}
function bindGenderToggle(selId,inpId){
  var sel=document.getElementById(selId);if(!sel)return;
  sel.addEventListener('change',function(){
    var inp=document.getElementById(inpId);
    var show=this.value==='custom';
    inp.style.display=show?'':'none';
    if(show)inp.focus();
  });
}

async function call(path,method,body){
  method=method||'GET';
  var o={method:method,headers:{'Content-Type':'application/json'}};
  if(S.token)o.headers['Authorization']='Bearer '+S.token;
  if(body)o.body=JSON.stringify(body);
  try{
    var r=await fetch(apiUrl(path),o),t=await r.text();
    var d;try{d=JSON.parse(t);}catch(e){return{error:'服务器响应异常'};}
    /* 接收服务端滑动续签的新 token，自动保存（隐私模式等场景 localStorage 可能被禁，写入失败不能中断请求） */
    var newTok=r.headers.get('X-Renewed-Token');
    if(newTok){
      S.token=newTok;
      try{localStorage.setItem('chat_tok',newTok);}catch(e2){}
    }
    /* 登录态失效：统一提示并踢回登录页。
       注意：登录/注册接口也用 401 返回"账号或密码错误"等业务错误，
       必须排除，否则真实报错被吞掉、表单被强制清空，表现为"怎么都登不进去" */
    if(r.status===401&&path.indexOf('/api/auth/')!==0){
      toast('登录已过期，请重新登录');
      doLogout();
      return{error:'登录已过期，请重新登录'};
    }
    return d;
  }
  catch(e){return{error:'网络请求失败'};}
}
function v(id){return(document.getElementById(id).value||'').trim();}
function showErr(el,msg){el.textContent=msg;el.classList.add('on');setTimeout(function(){el.classList.remove('on');},5000);}
function toast(msg,dur){var t=document.getElementById('toast');t.textContent=msg;t.classList.add('on');clearTimeout(t._t);t._t=setTimeout(function(){t.classList.remove('on');},dur||2800);}
function closeOv(id){document.getElementById(id).classList.remove('on');}
function openOv(id){document.getElementById(id).classList.add('on');}
function mob(){return window.innerWidth<=768;}
function esc(s){if(!s)return'';return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');}
function isImgMsg(c){return c&&c.startsWith('[img]')&&c.endsWith('[/img]');}
/* ============================================================
   图片两段式上传：10KB 占位缩略图 + 主图
   - 消息统一格式：[img]主图|缩略图[/img]（兼容旧格式只有主图）
   - 朋友圈/评论图片数组元素统一为 {url, thumb}，兼容旧的纯字符串
   ============================================================ */
function parseImgContent(c){
    var raw=(c||'').slice(5,(c||'').length-6);
    var i=raw.indexOf('|');
    if(i<0)return{main:raw,thumb:''};
    return{main:raw.slice(0,i),thumb:raw.slice(i+1)};
}
function normalizeImgEntry(x){
    if(!x)return{url:'',thumb:''};
    if(typeof x==='string')return{url:x,thumb:''};
    if(typeof x==='object')return{url:x.url||'',thumb:x.thumb||''};
    return{url:'',thumb:''};
}
/* 生成 <= maxBytes 的低质量缩略图（默认 10KB），用于秒开占位 */
function makeLowQualityThumb(file,maxBytes){
    maxBytes=maxBytes||10*1024;
    return new Promise(function(resolve){
        if(!file||!/^image\//.test(file.type||'')){resolve(null);return;}
        var img=new Image(),url='';
        try{url=URL.createObjectURL(file);}catch(e){resolve(null);return;}
        var done=function(b){try{URL.revokeObjectURL(url);}catch(e){}resolve(b||null);};
        img.onload=function(){
            try{
                var w=img.naturalWidth,h=img.naturalHeight;
                if(!w||!h){done(null);return;}
                var maxSide=240;
                var scale=Math.min(1,maxSide/Math.max(w,h));
                var cw=Math.max(1,Math.round(w*scale)),ch=Math.max(1,Math.round(h*scale));
                var cv=document.createElement('canvas');
                cv.width=cw;cv.height=ch;
                cv.getContext('2d').drawImage(img,0,0,cw,ch);
                var q=0.65;
                (function step(){
                    cv.toBlob(function(b){
                        if(!b){done(null);return;}
                        if(b.size<=maxBytes||q<=0.28){done(b);return;}
                        q-=0.08;step();
                    },'image/jpeg',q);
                })();
            }catch(e){done(null);}
        };
        img.onerror=function(){done(null);};
        img.src=url;
    });
}
/* 头像专用压缩：最大边 256px，目标 30KB 内，清晰且秒开 */
function compressAvatar(file){
    return new Promise(function(resolve){
        if(!file||!/^image\//.test(file.type||'')){resolve(file);return;}
        var img=new Image(),url='';
        try{url=URL.createObjectURL(file);}catch(e){resolve(file);return;}
        var done=function(b){try{URL.revokeObjectURL(url);}catch(e){}resolve(b||file);};
        img.onload=function(){
            try{
                var w=img.naturalWidth,h=img.naturalHeight;
                if(!w||!h){done(null);return;}
                var maxSide=256;
                var scale=Math.min(1,maxSide/Math.max(w,h));
                var cw=Math.max(1,Math.round(w*scale)),ch=Math.max(1,Math.round(h*scale));
                var cv=document.createElement('canvas');
                cv.width=cw;cv.height=ch;
                cv.getContext('2d').drawImage(img,0,0,cw,ch);
                var MAX=30*1024,q=0.82;
                (function step(){
                    cv.toBlob(function(b){
                        if(!b){done(null);return;}
                        if(b.size<=MAX||q<=0.4){done(b);return;}
                        q-=0.08;step();
                    },'image/jpeg',q);
                })();
            }catch(e){done(null);}
        };
        img.onerror=function(){done(null);};
        img.src=url;
    });
}
/* ============================================================
   图片上传实时进度悬浮窗（UF）
   - 自动在任意发图 / 上传图片时弹出，实时显示上传进度
   - 明确提示「请勿刷新浏览器，请耐心等待」并挂接 beforeunload 防误刷新
   - 支持点击「收起」折叠为右侧边缘进度胶囊，点击胶囊随时展开
   ============================================================ */
var UF=(function(){
    var tasks=[],seq=0,collapsed=false,hideTimer=0,bound=false,unloadBound=false;
    var RING_C=78.54;
    var ICO_UP='<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>';
    var ICO_OK='<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>';
    var ICO_ERR='<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>';

    function fmtBytes(n){
        n=Number(n)||0;
        if(n<1024)return Math.max(0,Math.round(n))+' B';
        if(n<1024*1024)return (n/1024).toFixed(n<100*1024?1:0)+' KB';
        return (n/(1024*1024)).toFixed(2)+' MB';
    }
    function onBeforeUnload(e){
        e.preventDefault();
        e.returnValue='图片正在上传中，刷新或关闭页面将中断上传';
        return e.returnValue;
    }
    function syncUnloadGuard(hasActive){
        if(hasActive&&!unloadBound){
            window.addEventListener('beforeunload',onBeforeUnload);
            unloadBound=true;
        }else if(!hasActive&&unloadBound){
            window.removeEventListener('beforeunload',onBeforeUnload);
            unloadBound=false;
        }
    }
    function ensureEl(){
        var wrap=document.getElementById('upload-float');
        if(!wrap){
            wrap=document.createElement('div');
            wrap.className='uf-wrap';
            wrap.id='upload-float';
            wrap.setAttribute('aria-live','polite');
            wrap.innerHTML=
                '<div class="uf-card" id="uf-card">'+
                  '<div class="uf-head">'+
                    '<div class="uf-title-wrap">'+
                      '<div class="uf-ico" id="uf-ico" aria-hidden="true">'+ICO_UP+'</div>'+
                      '<div class="uf-title-col">'+
                        '<div class="uf-title" id="uf-title">正在上传图片</div>'+
                        '<div class="uf-sub" id="uf-sub">准备中…</div>'+
                      '</div>'+
                    '</div>'+
                    '<div class="uf-head-right">'+
                      '<span class="uf-overall-pct" id="uf-overall-pct">0%</span>'+
                      '<button type="button" class="uf-fold-btn" id="uf-fold-btn" title="折叠到侧边" aria-label="折叠到侧边">'+
                        '<svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="13 17 18 12 13 7"/><polyline points="6 17 11 12 6 7"/></svg>'+
                        '<span>收起</span>'+
                      '</button>'+
                      '<button type="button" class="uf-close-btn" id="uf-close-btn" title="关闭" aria-label="关闭" style="display:none">✕</button>'+
                    '</div>'+
                  '</div>'+
                  '<div class="uf-warn" id="uf-warn"><span class="uf-warn-dot" aria-hidden="true"></span><span id="uf-warn-txt">请勿刷新浏览器，请耐心等待</span></div>'+
                  '<div class="uf-total-track"><div class="uf-total-fill" id="uf-total-fill"></div></div>'+
                  '<div class="uf-list" id="uf-list"></div>'+
                '</div>'+
                '<button type="button" class="uf-tab" id="uf-tab" title="展开上传进度" aria-label="展开上传进度">'+
                  '<span class="uf-tab-arrow" aria-hidden="true"><svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg></span>'+
                  '<span class="uf-ring" aria-hidden="true"><svg viewBox="0 0 32 32" width="28" height="28"><circle class="uf-ring-bg" cx="16" cy="16" r="12.5"></circle><circle class="uf-ring-fg" id="uf-ring-fg" cx="16" cy="16" r="12.5"></circle></svg><span class="uf-ring-ico" id="uf-ring-ico">↑</span></span>'+
                  '<span class="uf-tab-txt"><b id="uf-tab-pct">0%</b><em id="uf-tab-sub">上传中</em></span>'+
                '</button>';
            document.body.appendChild(wrap);
        }
        if(!bound){
            bound=true;
            var fb=document.getElementById('uf-fold-btn');
            var tb=document.getElementById('uf-tab');
            var cb=document.getElementById('uf-close-btn');
            if(fb)fb.onclick=function(){collapsed=true;render();};
            if(tb)tb.onclick=function(){collapsed=false;render();};
            if(cb)cb.onclick=function(){reset();};
        }
        return wrap;
    }
    function clearTaskTimer(t){
        if(t&&t._timer){clearInterval(t._timer);t._timer=null;}
    }
    function revokeTaskThumb(t){
        if(t&&t.thumbUrl){try{URL.revokeObjectURL(t.thumbUrl);}catch(e){}t.thumbUrl='';}
    }
    function pruneFinishedIfIdle(){
        var hasActive=tasks.some(function(t){return t.state==='queued'||t.state==='active';});
        if(!hasActive&&tasks.length){
            tasks.forEach(function(t){clearTaskTimer(t);revokeTaskThumb(t);});
            tasks=[];
            collapsed=false;
            var list=document.getElementById('uf-list');
            if(list)list.innerHTML='';
        }
    }
    function checkAutoHide(){
        clearTimeout(hideTimer);hideTimer=0;
        if(!tasks.length)return;
        var hasActive=tasks.some(function(t){return t.state==='queued'||t.state==='active';});
        if(hasActive)return;
        var hasErr=tasks.some(function(t){return t.state==='err';});
        if(!hasErr){
            hideTimer=setTimeout(function(){
                var stillIdle=!tasks.some(function(t){return t.state==='queued'||t.state==='active';});
                if(stillIdle)reset();
            },2400);
        }
    }
    function render(){
        var wrap=ensureEl();
        if(!tasks.length){
            wrap.classList.remove('on','collapsed','is-active','is-done','is-err');
            syncUnloadGuard(false);
            return;
        }
        var total=tasks.length,doneN=0,errN=0,activeN=0,sumPct=0;
        tasks.forEach(function(t){
            if(t.state==='done')doneN++;
            else if(t.state==='err')errN++;
            else activeN++;
            sumPct+=(t.state==='done'?100:(t.pct||0));
        });
        var avgPct=Math.max(0,Math.min(100,Math.round(sumPct/total)));
        var isActive=activeN>0;
        var isErr=!isActive&&errN>0;
        var isDone=!isActive&&errN===0;

        syncUnloadGuard(isActive);
        wrap.classList.add('on');
        wrap.classList.toggle('collapsed',collapsed);
        wrap.classList.toggle('is-active',isActive);
        wrap.classList.toggle('is-done',isDone);
        wrap.classList.toggle('is-err',isErr);

        var ico=document.getElementById('uf-ico');
        if(ico){
            var wantIco=isActive?ICO_UP:(isErr?ICO_ERR:ICO_OK);
            if(ico.dataset.st!==(isActive?'a':(isErr?'e':'d'))){
                ico.dataset.st=isActive?'a':(isErr?'e':'d');
                ico.innerHTML=wantIco;
            }
        }
        var title=document.getElementById('uf-title');
        var sub=document.getElementById('uf-sub');
        var opct=document.getElementById('uf-overall-pct');
        var closeBtn=document.getElementById('uf-close-btn');
        var warn=document.getElementById('uf-warn');
        var warnTxt=document.getElementById('uf-warn-txt');
        var totalFill=document.getElementById('uf-total-fill');

        if(isActive){
            if(title)title.textContent=total>1?('正在上传图片 ('+(doneN+errN+1<=total?doneN+errN+1:total)+'/'+total+')'):'正在上传图片';
            if(sub)sub.textContent=total>1?('已完成 '+doneN+' / '+total+' 张'):(tasks[0].label||'图片上传');
            if(opct)opct.textContent=avgPct+'%';
            if(closeBtn)closeBtn.style.display='none';
            if(warn){warn.classList.remove('done','err');}
            if(warnTxt)warnTxt.textContent='请勿刷新浏览器，请耐心等待';
        }else if(isDone){
            if(title)title.textContent=total>1?('全部 '+total+' 张图片上传完成'):'图片上传完成';
            if(sub)sub.textContent='已完成全部上传任务';
            if(opct)opct.textContent='100%';
            if(closeBtn)closeBtn.style.display='';
            if(warn){warn.classList.remove('err');warn.classList.add('done');}
            if(warnTxt)warnTxt.textContent='上传完成，即将自动收起';
        }else{
            if(title)title.textContent=total>1?('上传结束（'+errN+' 张失败）'):'图片上传失败';
            if(sub)sub.textContent=doneN>0?('成功 '+doneN+' 张 · 失败 '+errN+' 张'):'请检查网络连接后重试';
            if(opct)opct.textContent=errN===total?'失败':(avgPct+'%');
            if(closeBtn)closeBtn.style.display='';
            if(warn){warn.classList.remove('done');warn.classList.add('err');}
            if(warnTxt)warnTxt.textContent=total>1?'部分图片上传失败，请检查网络后重试':'图片上传失败，请检查网络后重试';
        }
        if(totalFill)totalFill.style.width=(isDone?100:avgPct)+'%';

        /* 侧边折叠胶囊同步更新 */
        var ringFg=document.getElementById('uf-ring-fg');
        var ringIco=document.getElementById('uf-ring-ico');
        var tabPct=document.getElementById('uf-tab-pct');
        var tabSub=document.getElementById('uf-tab-sub');
        var ringPct=isDone?100:avgPct;
        if(ringFg)ringFg.style.strokeDashoffset=(RING_C*(1-ringPct/100)).toFixed(2);
        if(ringIco)ringIco.textContent=isActive?'↑':(isErr?'!':'✓');
        if(tabPct)tabPct.textContent=isActive?(avgPct+'%'):(isErr?'失败':'完成');
        if(tabSub)tabSub.textContent=total>1?(doneN+'/'+total):(isActive?'上传中':(isErr?'请重试':'已完成'));

        /* 列表按 task.id 增量更新，避免缩略图反复重绘闪烁 */
        var list=document.getElementById('uf-list');
        if(!list)return;
        tasks.forEach(function(t){
            var row=list.querySelector('[data-uf-id="'+t.id+'"]');
            if(!row){
                row=document.createElement('div');
                row.className='uf-item';
                row.setAttribute('data-uf-id',String(t.id));
                var thumbHtml=t.thumbUrl
                    ?'<img src="'+esc(t.thumbUrl)+'" alt="">'
                    :'🖼️';
                var showName=t.fileName?(t.label+' · '+t.fileName):t.label;
                row.innerHTML=
                    '<div class="uf-thumb">'+thumbHtml+'</div>'+
                    '<div class="uf-info">'+
                      '<div class="uf-row1"><span class="uf-name">'+esc(showName)+'</span><span class="uf-pct">0%</span></div>'+
                      '<div class="uf-bar"><div class="uf-bar-fill"></div></div>'+
                      '<div class="uf-meta"></div>'+
                    '</div>';
                list.appendChild(row);
            }
            row.className='uf-item '+t.state;
            var pEl=row.querySelector('.uf-pct');
            var bEl=row.querySelector('.uf-bar-fill');
            var mEl=row.querySelector('.uf-meta');
            var pctVal=t.state==='done'?100:Math.max(0,Math.min(100,Math.round(t.pct||0)));
            if(pEl)pEl.textContent=t.state==='done'?'✓ 100%':(t.state==='err'?'失败':(t.state==='queued'?'排队中':(pctVal+'%')));
            if(bEl)bEl.style.width=(t.state==='err'?Math.max(pctVal,15):pctVal)+'%';
            if(mEl)mEl.textContent=t.stage||'';
        });
    }
    function createTask(file,label,queued){
        clearTimeout(hideTimer);hideTimer=0;
        pruneFinishedIfIdle();
        var thumbUrl='';
        try{if(file&&typeof URL!=='undefined'&&URL.createObjectURL)thumbUrl=URL.createObjectURL(file);}catch(e){}
        var t={
            id:++seq,
            label:label||'图片',
            fileName:(file&&file.name)?file.name:'',
            size:(file&&file.size)||0,
            thumbUrl:thumbUrl,
            pct:queued?0:2,
            stage:queued?('等待上传 · '+fmtBytes((file&&file.size)||0)):'准备处理…',
            state:queued?'queued':'active',
            _timer:null
        };
        tasks.push(t);
        render();
        return{
            setStage:function(text,pct){
                clearTaskTimer(t);
                t.state='active';
                if(typeof pct==='number')t.pct=Math.max(t.pct,Math.min(99,pct));
                if(text)t.stage=text;
                render();
            },
            setUploadProgress:function(loaded,total,ratio){
                clearTaskTimer(t);
                t.state='active';
                var r=typeof ratio==='number'?ratio:(total>0?loaded/total:0);
                r=Math.max(0,Math.min(1,r));
                var mapped=10+r*68;
                t.pct=Math.max(t.pct,Math.min(78,mapped));
                if(total>0){
                    t.stage='上传中 · '+fmtBytes(Math.min(loaded,total))+' / '+fmtBytes(total);
                }else{
                    t.stage='正在上传图片…';
                }
                render();
            },
            startServerProcessing:function(text){
                if(t.state==='done'||t.state==='err')return;
                t.state='active';
                t.pct=Math.max(t.pct,78);
                t.stage=text||'服务器转存图床中…';
                render();
                if(t._timer)return;
                t._timer=setInterval(function(){
                    if(t.state!=='active'){clearTaskTimer(t);return;}
                    if(t.pct<95){
                        t.pct=Math.min(95,t.pct+(95-t.pct)*0.09+0.35);
                        render();
                    }
                },260);
            },
            done:function(msg){
                clearTaskTimer(t);
                t.state='done';
                t.pct=100;
                t.stage=msg||'上传完成';
                render();
                checkAutoHide();
            },
            fail:function(msg){
                clearTaskTimer(t);
                t.state='err';
                t.stage=msg||'上传失败';
                render();
                checkAutoHide();
            }
        };
    }
    function reset(){
        clearTimeout(hideTimer);hideTimer=0;
        tasks.forEach(function(t){clearTaskTimer(t);revokeTaskThumb(t);});
        tasks=[];
        collapsed=false;
        var list=document.getElementById('uf-list');
        if(list)list.innerHTML='';
        var wrap=document.getElementById('upload-float');
        if(wrap)wrap.classList.remove('on','collapsed','is-active','is-done','is-err');
        syncUnloadGuard(false);
    }
    return{
        start:function(file,label){return createTask(file,label,false);},
        queue:function(file,label){return createTask(file,label,true);},
        reset:reset,
        fmtBytes:fmtBytes
    };
})();

/* 通过 XMLHttpRequest 上传图片到后端 imgbb 接口，支持实时上传进度回调 */
function uploadToImgbb(file,name,onProgress){
    return new Promise(function(resolve){
        try{
            var fd=new FormData();
            fd.append('image',file,name||'image.jpg');
            var xhr=new XMLHttpRequest();
            xhr.open('POST',apiUrl('/api/upload/imgbb'),true);
            xhr.timeout=90000;
            if(S.token)xhr.setRequestHeader('Authorization','Bearer '+S.token);
            if(xhr.upload&&typeof onProgress==='function'){
                xhr.upload.onprogress=function(e){
                    var total=(e&&e.lengthComputable&&e.total)?e.total:((file&&file.size)||1);
                    var loaded=(e&&e.loaded)?e.loaded:0;
                    onProgress({phase:'upload',loaded:loaded,total:total,ratio:Math.max(0,Math.min(1,loaded/total))});
                };
                xhr.upload.onload=function(){
                    var sz=(file&&file.size)||0;
                    onProgress({phase:'processing',loaded:sz,total:sz,ratio:1});
                };
            }
            xhr.onload=function(){
                try{
                    var newTok=xhr.getResponseHeader('X-Renewed-Token');
                    if(newTok){
                        S.token=newTok;
                        try{localStorage.setItem('chat_tok',newTok);}catch(e2){}
                    }
                    if(xhr.status===401){
                        toast('登录已过期，请重新登录');
                        doLogout();
                        resolve('');
                        return;
                    }
                    var d=JSON.parse(xhr.responseText||'{}');
                    if(!d||!d.data||!d.data.url){resolve('');return;}
                    resolve(d.data.url);
                }catch(e){resolve('');}
            };
            xhr.onerror=function(){resolve('');};
            xhr.ontimeout=function(){resolve('');};
            xhr.onabort=function(){resolve('');};
            xhr.send(fd);
        }catch(e){resolve('');}
    });
}
/* 并行生成并上传 10KB 占位图与主图（original=true 表示用户选的原图，否则压缩到 1MB 内），缩短一半上传等待时间 */
async function uploadWithThumb(file,original,task){
    var mainRatio=0,thumbRatio=0,mainLoaded=0,mainTotal=(file&&file.size)||0;
    var mainStarted=false,mainUploaded=false,thumbUploaded=false;
    function syncProg(){
        if(!task)return;
        if(mainUploaded&&thumbUploaded){
            task.startServerProcessing('服务器转存图床中…');
            return;
        }
        var combined=mainRatio*0.9+thumbRatio*0.1;
        if(!mainStarted){
            task.setStage(original?'正在准备原图…':'正在压缩优化图片…',Math.round(6+combined*10));
            return;
        }
        task.setUploadProgress(mainLoaded,mainTotal,combined);
    }
    if(task)task.setStage(original?'正在准备原图…':'正在压缩优化图片…',6);
    var thumbP=(async function(){
        try{
            var tb=await makeLowQualityThumb(file,10*1024);
            if(!tb){thumbRatio=1;thumbUploaded=true;syncProg();return '';}
            return await uploadToImgbb(tb,'thumb.jpg',function(p){
                if(p.phase==='upload'){thumbRatio=p.ratio;syncProg();}
                else if(p.phase==='processing'){thumbRatio=1;thumbUploaded=true;syncProg();}
            });
        }catch(e){thumbRatio=1;thumbUploaded=true;syncProg();return '';}
    })();
    var mainP=(async function(){
        var mainBlob=original?file:await compressImage(file);
        mainTotal=(mainBlob&&mainBlob.size)||mainTotal;
        mainStarted=true;
        if(task)task.setStage('开始上传 ('+UF.fmtBytes(mainTotal)+')…',10);
        return await uploadToImgbb(mainBlob,(mainBlob&&mainBlob.name)||'image.jpg',function(p){
            if(p.phase==='upload'){
                mainLoaded=p.loaded;
                if(p.total)mainTotal=p.total;
                mainRatio=p.ratio;
                syncProg();
            }else if(p.phase==='processing'){
                mainLoaded=mainTotal;
                mainRatio=1;
                mainUploaded=true;
                syncProg();
            }
        });
    })();
    var res=await Promise.all([mainP,thumbP]);
    return{url:res[0],thumb:res[1]};
}
/* 朋友圈/评论图片 HTML：默认加载 10KB 占位图，点击再加载主图 */
function isLocalMediaUrl(u){
    u=String(u||'').trim();
    if(!u)return false;
    if(u.indexOf('upload_serve.php')===0||u.indexOf('/upload_serve.php')===0||u.indexOf('/')===0||u.indexOf('data:')===0||u.indexOf('blob:')===0)return true;
    try{var p=new URL(u,location.href);if(p.origin===location.origin)return true;}catch(e){}
    return false;
}
function mediaSrc(u){
    u=String(u||'').trim();
    if(!u)return '';
    if(isLocalMediaUrl(u))return u;
    return apiUrl('/api/proxy/image?url='+encodeURIComponent(fixUrl(u)));
}
function momentImgHtml(item,w,h){
    var e=normalizeImgEntry(item);
    if(!e.url)return '';
    var thumbSrc=e.thumb?mediaSrc(e.thumb):mediaSrc(imgThumb(e.url,'md'));
    var mainSrc=mediaSrc(e.url);
    return '<img class="ph-img m-grid-img" loading="lazy" decoding="async" src="'+esc(thumbSrc)+'"'
        +' data-main="'+esc(mainSrc)+'" data-thumb="'+esc(thumbSrc)+'"'
        +' style="width:'+w+'px;height:'+h+'px;object-fit:cover;border-radius:4px;cursor:pointer;"'
        +' onload="this.classList.add(\'ok\')" onerror="phErr(this)">';
}
function momentCommentImgHtml(raw){
    if(!raw)return '';
    var list=[];
    try{
        var arr=JSON.parse(raw);
        list=Array.isArray(arr)?arr:[raw];
    }catch(e){list=[raw];}
    return list.map(function(it){
        var e=normalizeImgEntry(it);
        if(!e.url)return '';
        var main=mediaSrc(e.url);
        var thumb=e.thumb?mediaSrc(e.thumb):'';
        return ' <span style="color:#07C160;cursor:pointer;font-size:12px;margin-left:4px;" data-viewimg="'+esc(main)+'" data-viewthumb="'+esc(thumb)+'">[查看附图]</span>';
    }).join('');
}
function bindMomentMediaClick(boxId){
    var box=document.getElementById(boxId);
    if(!box)return;
    box.addEventListener('click',function(e){
        var img=e.target.closest('img.m-grid-img');
        if(img){openImgView(img.dataset.main,0,img.dataset.thumb||'');return;}
        var v=e.target.closest('[data-viewimg]');
        if(v){openImgView(v.dataset.viewimg,0,v.dataset.viewthumb||'');}
    });
}
/* 【修复 ERR_ADDRESS_INVALID】规范化图片/头像地址（本地相对路径不补 https://） */
function fixUrl(u){
  u=String(u||'').trim();
  if(!u)return'';
  if(isLocalMediaUrl(u))return u;
  if(u.indexOf('//')===0)return'https:'+u;
  if(!/^https?:\/\//i.test(u))return'https://'+u;
  return u;
}
function imgThumb(url, size) {
  if (!url) return '';
  url=fixUrl(url);
  if (url.indexOf('ibb.co') > -1 && !url.match(/\.(th|md)\.[a-zA-Z0-9]+$/i)) {
    return url.replace(/(\.[a-zA-Z0-9]+)$/i, '.' + (size || 'md') + '$1');
  }
  return url;
}
function getImgUrl(c){
  var p=parseImgContent(c);
  if(p.thumb)return mediaSrc(p.thumb);
  return mediaSrc(imgThumb(p.main,'md'));
}
function avatarUrl(raw){return mediaSrc(imgThumb(raw,'th'));}
/* 大图查看 / 直接引用原始地址的场合也统一走 mediaSrc */
function rawImgUrl(u){return mediaSrc(u);}
function renderBubble(c){
    if(isImgMsg(c)){
        var st='max-width:200px;max-width:58vw;max-height:240px;width:auto;height:auto;'
             +'object-fit:contain;display:block;border-radius:8px;min-width:0;';
        var p=parseImgContent(c);
        var main=fixUrl(p.main||'');
        var disp=p.thumb?mediaSrc(p.thumb):mediaSrc(imgThumb(main,'md'));
        return '<img class="msg-img ph-img" loading="lazy" decoding="async" src="'+disp+'"'
             +' style="'+st+'" alt="图片" data-raw="'+esc(main)+'" data-thumb="'+esc(disp)+'"'
             +' onerror="phErr(this)" onload="this.classList.add(\'ok\')">';
    }
    return esc(c);
}
function fmtT(u){var d=new Date(u*1000),n=new Date(),df=Math.floor((n-d)/86400000);if(df===0)return d.toLocaleTimeString('zh-CN',{hour:'2-digit',minute:'2-digit'});if(df===1)return'昨天';if(df<7)return'周'+['日','一','二','三','四','五','六'][d.getDay()];return d.toLocaleDateString('zh-CN',{month:'short',day:'numeric'});}
function fmtF(u){var d=new Date(u*1000),n=new Date();if(d.toDateString()===n.toDateString())return d.toLocaleTimeString('zh-CN',{hour:'2-digit',minute:'2-digit',second:'2-digit'});return d.toLocaleString('zh-CN',{month:'numeric',day:'numeric',hour:'2-digit',minute:'2-digit'});}
function fmtD(u){return new Date(u*1000).toLocaleDateString('zh-CN',{year:'numeric',month:'long',day:'numeric'});}
/* 精确显示北京时间（UTC+8），不依赖访问者本地时区 */
function fmtBeijing(u){
  try{
    return new Date(u*1000).toLocaleString('zh-CN',{timeZone:'Asia/Shanghai',hour12:false,
      year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit'})+' (北京时间)';
  }catch(e){
    var d=new Date((u+8*3600)*1000);
    return d.getUTCFullYear()+'-'+('0'+(d.getUTCMonth()+1)).slice(-2)+'-'+('0'+d.getUTCDate()).slice(-2)+' '+
      ('0'+d.getUTCHours()).slice(-2)+':'+('0'+d.getUTCMinutes()).slice(-2)+':'+('0'+d.getUTCSeconds()).slice(-2)+' (北京时间)';
  }
}
function aiThinkHtml(m,open,streaming){
  if(!m.reasoning&&!m._thinking)return '';
  var tr=(!streaming&&typeof marked!=='undefined'&&m.reasoning)
    ?marked.parse(m.reasoning)
    :esc(m.reasoning||'').replace(/\n/g,'<br>');
  var sec=(m._thinkSeconds!=null)?m._thinkSeconds
         :(m.reasoning_seconds!=null?parseFloat(m.reasoning_seconds):null);
  var secTxt=(sec!=null&&!isNaN(sec))?sec.toFixed(1):null;
  var label=m._thinking
    ?('🤔 正在思考…'+(secTxt!=null?(' '+secTxt+' 秒'):''))
    :('💭 已深度思考'+(secTxt!=null?('（用时 '+secTxt+' 秒）'):''));
  return '<details class="ai-think"'+(open?' open':'')+'><summary>'+label+'</summary><div class="ai-think-body">'+tr+'</div></details>';
}

/* 头像渲染：有 avatar 显示图片，否则回退到性别 emoji */
function avEl(el,u,w,h,fs,r){
  if(!el)return;
  if(u&&u.avatar){
    el.style.cssText='width:'+w+';height:'+h+';border-radius:'+r+';flex-shrink:0;overflow:hidden;background:#E5E7EB';
    el.innerHTML='<img class="ph-av" loading="lazy" decoding="async" src="'+avatarUrl(u.avatar)+'" style="width:100%;height:100%;object-fit:cover" alt="" onload="this.classList.add(\'ok\')" onerror="phErr(this)">';
    return;
  }
  var c=gColor(u&&u.gender),e=gEmoji(u&&u.gender);
  el.innerHTML='';
  el.style.cssText='width:'+w+';height:'+h+';background:'+c+';font-size:'+fs+';border-radius:'+r+';display:flex;align-items:center;justify-content:center;flex-shrink:0;user-select:none';
  el.textContent=e;
}
function setAv(id,u,w,h,fs,r){avEl(document.getElementById(id),u,w,h,fs,r);}
function avS(u,w,h,fs,r){
  if(u&&u.avatar){
        return{sty:'width:'+w+';height:'+h+';border-radius:'+r+';flex-shrink:0;overflow:hidden;background:#E5E7EB', em:'<img class="ph-av" loading="lazy" decoding="async" src="'+avatarUrl(u.avatar)+'" style="width:100%;height:100%;object-fit:cover" alt="" onload="this.classList.add(\'ok\')" onerror="phErr(this)">'};
  }
  var c=gColor(u&&u.gender),e=gEmoji(u&&u.gender);
  return{sty:'width:'+w+';height:'+h+';background:'+c+';font-size:'+fs+';border-radius:'+r+';display:flex;align-items:center;justify-content:center;flex-shrink:0;user-select:none',em:e};
}
/* 显示名称：有备注时显示 备注名（真实姓名），无备注显示原名 */
function dispName(u){if(!u)return'';var r=(u.remark||'').trim();return r?(r+'（'+(u.username||'')+'）'):(u.username||'');}
function gAvSty(w,h,fs,r){return'width:'+w+';height:'+h+';background:linear-gradient(135deg,#06AD56,#059A4D);font-size:'+fs+';border-radius:'+r+';display:flex;align-items:center;justify-content:center;flex-shrink:0;color:#fff;font-weight:700';}
function gInit(name){return esc(name?name.charAt(0).toUpperCase():'G');}

/* ====== 图形验证码 ====== */
var CAP = {login:'', reg:'', pub:''};
var _CAP_IMG = {login:'la-cap-img', reg:'ru-cap-img', pub:'pub-cap-img'};

async function loadCaptcha(key){
  var img = document.getElementById(_CAP_IMG[key]);
  if(!img) return;
  img.removeAttribute('src');
  try{
    var r = await fetch(API_BASE + 'captcha.php?_=' + Date.now(), {cache:'no-store'});
    var d = await r.json();
    if(d && d.token && d.image){
      CAP[key] = d.token;
      img.src = d.image;
      img.alt = '验证码';
    } else {
      CAP[key] = '';
      img.alt = '加载失败，点击重试';
    }
  }catch(e){
    CAP[key] = '';
    img.alt = '加载失败，点击重试';
  }
}

function capReset(key, inputId){
  CAP[key] = '';
  var inp = document.getElementById(inputId);
  if(inp) inp.value = '';
  loadCaptcha(key);
}

(function bindCapClicks(){
  Object.keys(_CAP_IMG).forEach(function(key){
    var el = document.getElementById(_CAP_IMG[key]);
    if(!el) return;
    el.addEventListener('click', function(){
      loadCaptcha(key);
    });
  });
})();

(function boot(){
    var tok=null,usr=null;
    try{tok=localStorage.getItem('chat_tok');usr=localStorage.getItem('chat_usr');}catch(e){}
    if(tok&&usr){
        try{
            S.token=tok;S.user=JSON.parse(usr);showApp();setupPWA();
            return; /* 已登录：直接进聊天界面，不再加载登录页的验证码 */
        }catch(e){
            try{localStorage.removeItem('chat_tok');localStorage.removeItem('chat_usr');}catch(e2){}
            /* 本地数据损坏：撤掉 index.php 注入的"免登录首帧"样式，恢复显示登录页 */
            var ps=document.getElementById('preboot-style');
            if(ps&&ps.parentNode)ps.parentNode.removeChild(ps);
            var au=document.getElementById('auth');
            if(au)au.style.display='flex';
        }
    }
    setupPWA();
    /* 只有真正展示登录界面时才加载图形验证码，避免已登录用户每次进站都白白请求 */
    loadCaptcha('login');
    /* 注册验证码延迟到用户切换到"注册"tab 时再加载（见 aTab），减少首次进站请求数 */
})();

function setupPWA(){
  var ua=navigator.userAgent.toLowerCase();
  var isIOS=/iphone|ipad|ipod/.test(ua),isAnd=/android/.test(ua);
  var isSA=window.matchMedia('(display-mode:standalone)').matches||window.navigator.standalone;
  if(isSA)return;
  var box=document.getElementById('pwa-box'),steps=document.getElementById('pwa-steps');
  if(!box||!steps)return; /* 元素缺失时直接跳过，不让 PWA 提示中断整个脚本 */
  box.classList.add('on');
  if(isIOS){steps.innerHTML='<div class="pwa-step"><span>1.</span><b>点击底部分享按钮（方块+箭头）</b></div><div class="pwa-step"><span>2.</span><b>选择「添加到主屏幕」</b></div><div class="pwa-step"><span>3.</span><b>点击右上角「添加」</b></div>';}
  else if(isAnd){steps.innerHTML='<div class="pwa-step"><span>1.</span><b>点击浏览器右上角菜单</b></div><div class="pwa-step"><span>2.</span><b>选择「添加到主屏幕」</b></div>';}
  else{steps.innerHTML='<div class="pwa-step"><span>点击地址栏右侧安装图标，将 '+esc((window.__SITE_CONFIG__&&window.__SITE_CONFIG__.brand&&window.__SITE_CONFIG__.brand.name)||'iLykChat')+' 安装为桌面应用</span></div>';}
}

/* ====== SSE 连接管理 ====== */
function connectSSE(){
  if(S.es){try{S.es.close();}catch(e){}S.es=null;}
  if(!S.token)return;
  var p='token='+encodeURIComponent(S.token);
  if(S.cur){
    p+='&type='+(S.isGroup?'group':'private')
     +'&id='+(S.isGroup?S.cur.gid:S.cur.id)
     +'&after='+S.lastId+'&afterEvent='+S.lastEventId;
  }else{
    p+='&type=global';
  }
  var es=new EventSource(SSE_BASE+'sse.php?'+p);
  S.es=es;
  es.addEventListener('message_new',function(e){
    var m;try{m=JSON.parse(e.data);}catch(err){return;}
    if(!S.cur)return;
    if(S.msgs.find(function(x){return x.id===m.id;}))return;
    appendMsg(m,S.isGroup);loadChats();
  });
  es.addEventListener('msg_event',function(e){
    var ev;try{ev=JSON.parse(e.data);}catch(err){return;}
    applyMsgEvent(ev);
    if(ev.id>S.lastEventId)S.lastEventId=ev.id;
    loadChats();
  });
  es.addEventListener('sync',function(e){
    var f=null;try{f=JSON.parse(e.data);}catch(_){}
    var all=!f||typeof f.chats!=='boolean';          /* 没有标记（旧服务端 / 降级模式）→ 全部刷新 */
    if(all||f.chats)loadChats();
    if(all||f.reqs)loadReqs();
    if(all||f.ginv)loadGInvites();
    if(!all&&f.reqs&&f.chats)loadFriends();            /* 好友关系变化（通过 / 删除 / 拉黑）→ 通讯录也要刷新 */
  });
  es._errCnt=0;
  es.onerror=function(){
      /* 网络抖动 / 服务器重启 / 弱网都会触发 onerror，浏览器会按 retry:3000 自动重连。
         这里不再探测登录态：弱网下 call('/api/me') 常返回"网络请求失败"，
         会被误判成 token 失效导致用户被强制登出。真正的登录过期统一由 call() 处理。 */
      es._errCnt=(es._errCnt||0)+1;
  };
}
function closeSSE(){if(S.es){try{S.es.close();}catch(e){}S.es=null;}}

function aTab(t){['login','reg'].forEach(function(x){document.getElementById('tab-'+x).classList.toggle('on',x===t);document.getElementById(x==='login'?'lf':'rf').classList.toggle('on',x===t);});if(t==='reg'&&!CAP.reg)loadCaptcha('reg');}
async function doLogin(){
  var btn=document.getElementById('btn-login');
  if(btn&&btn.disabled)return; /* 防重复触发：早绑定与后文绑定可能同时存在，也防手抖连点 */
  var a=v('la'),p=v('lp'),e=document.getElementById('le');
  if(!a||!p){showErr(e,'请填写账号和密码');return;}
  var capOn=!window.__SITE_CONFIG__||window.__SITE_CONFIG__.captcha_enabled!==false;
  var cap=v('la-cap');
  if(capOn&&!cap){showErr(e,'请输入图中验证码');return;}
  /* 兼容缓存不一致（旧 index.php + 新 app.js）：勾选框节点可能不存在，
     直接取 .checked 会抛 TypeError 导致整个登录函数中断、点击无反应 */
  var ag=document.getElementById('la-agree');
  if(ag&&!ag.checked){showErr(e,'请先勾选同意《隐私政策与服务条款》');return;}
  btn.disabled=true;btn.textContent='登录中…';
  var d=await call('/api/auth/login','POST',{
    login:a,password:p,
    captcha_token:CAP.login, captcha_code:cap
  });
  btn.disabled=false;btn.textContent='登 录';
  if(d.error){showErr(e,d.error);capReset('login','la-cap');return;}
  onAuth(d.token,d.user);
}
async function doReg(){
  var btn=document.getElementById('btn-reg');
  if(btn&&btn.disabled)return; /* 防重复触发 */
  var u=v('ru'),em=v('re'),id=v('ri'),p=v('rp'),c=v('rc'),r=v('rr'),
  e=document.getElementById('ree');
  if(!u){showErr(e,'请填写用户名');return;}
  if(!em){showErr(e,'请填写邮箱');return;}
  if(p.length<6){showErr(e,'密码至少6位');return;}
  if(id&&!/^[a-z0-9_-]{4,20}$/.test(id.toLowerCase())){showErr(e,'账号ID为4-20位字母数字下划线');return;}
  if(!genderInputValid('rg','rg-custom')){showErr(e,'请填写自定义性别');return;}
  var capOn=!window.__SITE_CONFIG__||window.__SITE_CONFIG__.captcha_enabled!==false;
  var cap=v('ru-cap');
  if(capOn&&!cap){showErr(e,'请输入图中验证码');return;}
  /* 同上：判空保护，防止节点缺失时注册流程中断 */
  var ag=document.getElementById('ru-agree');
  if(ag&&!ag.checked){showErr(e,'请先勾选同意《隐私政策与服务条款》');return;}
  var g=readGender('rg','rg-custom');
  btn.disabled=true;btn.textContent='创建中…';
  var d=await call('/api/auth/register','POST',{
    username:u,email:em,password:p,gender:g,country:c,region:r,account_id:id,
    captcha_token:CAP.reg, captcha_code:cap
  });
  btn.disabled=false;btn.textContent='创建账号';
  if(d.error){showErr(e,d.error);capReset('reg','ru-cap');return;}
  onAuth(d.token,d.user);
}
function onAuth(token,user){
  S.token=token;S.user=user;
  /* iOS 老版本 / 隐私浏览模式等场景 localStorage 写入会直接抛异常，
     若不兜底，登录请求明明成功却卡在这一步，表现为"点了登录没反应" */
  try{localStorage.setItem('chat_tok',token);}catch(e){}
  try{localStorage.setItem('chat_usr',JSON.stringify(user));}catch(e){}
  showApp();
}
function showApp(){
  /* 【ILYK_QR_V3 补丁①】扫码落地：登录成功后自动跳回 qr.php 显示名片
     - qr 参数以 u 开头 → 个人二维码（qr.php?id=xxx）
     - qr 参数以 g 开头 → 群邀请二维码（qr.php?gid=xxx） */
  try{
    var _qm=location.search.match(/[?&]qr=([a-zA-Z0-9_\-]+)/);
    if(_qm){
      var _qv=_qm[1];
      history.replaceState(null,'',location.pathname);
      var _param=(_qv.charAt(0)==='g')?'gid':'id';
      location.href='qr.php?'+_param+'='+encodeURIComponent(_qv);
      return;
    }
  }catch(e){}
  document.getElementById('auth').style.display='none';
  document.getElementById('app').style.display='flex';
  fillMe();
  switchTab('chats');
  refreshMe();
  loadChats();
  connectSSE();
  checkPushStatus();
  /* 非首屏数据错峰加载：优先保证 /api/me 与 /api/chats 尽快返回，减少并发争抢 PHP worker */
  setTimeout(function(){
    loadReqs();loadGInvites();loadFriends();
  }, 250);
  setTimeout(function(){
    loadBlocked();loadAnnounce();
  }, 600);
}
async function refreshMe(){
  var d=await call('/api/me');
  if(d&&!d.error){S.user=d;try{localStorage.setItem('chat_usr',JSON.stringify(d));}catch(e){}fillMe();}
}
async function doLogout(){
  closeSSE();
  if(typeof UF!=='undefined')UF.reset();
  clearTimeout(_lcTimer);_lcTimer=0;_lastChatsFetch=0;_lastFriendsFetch=0;
  S.token=null;S.user=null;S.cur=null;S.ginfo=null;
  S.chats=[];S.friends=[];S.reqs=[];S.ginvites=[];S.blocked=[];S.msgs=[];
  S.chatsShown=0;S.friendsShown=0;S.lastId=0;S.lastEventId=0;
  S_Moments.data=[];S_Moments.bg='';AI.msgs=[];
  CAP.login='';CAP.reg='';CAP.pub='';
  document.documentElement.classList.remove('chat-open');
  if(typeof setChatMax==='function')setChatMax(false);
  else document.documentElement.classList.remove('chat-max');
  CACHE.clearAll();
  /* localStorage 被禁用/受限时也不让登出流程报错中断 */
  try{localStorage.removeItem('chat_tok');localStorage.removeItem('chat_usr');}catch(e){}
  var ps=document.getElementById('preboot-style');if(ps&&ps.parentNode)ps.parentNode.removeChild(ps);
  document.getElementById('app').style.display='none';
  document.getElementById('auth').style.display='flex';
  aTab('login');
  document.getElementById('la').value='';document.getElementById('lp').value='';
  document.getElementById('la-cap').value='';document.getElementById('ru-cap').value='';
  loadCaptcha('login');
}

/* ===== 隐私条款弹窗 ===== */
var _tosCache='';
async function openTos(){
  openOv('tos-ov');
  var box=document.getElementById('tos-content');
  if(_tosCache){box.innerHTML=_tosCache;return;}
  box.innerHTML='<div class="ldots"><span></span><span></span><span></span></div>';
  try{
    var r=await fetch(apiUrl('/api/site/doc?type=tos&_='+Date.now()),{cache:'no-store'});
    var txt=await r.text();
    _tosCache=(typeof marked!=='undefined')?marked.parse(txt):esc(txt).replace(/\n/g,'<br>');
    box.innerHTML=_tosCache;
  }catch(e){
    box.innerHTML='<p style="color:#D32F2F;font-size:13px">条款加载失败，请点击重试</p>';
  }
}
/* 弹窗关闭 + 两个勾选框里的链接都用事件委托绑定 */
document.addEventListener('click',function(e){
  if(e.target.closest('.tos-link')){e.preventDefault();openTos();return;}
  if(e.target.id==='tos-close'){closeOv('tos-ov');return;}
  if(e.target.id==='tos-ov'){closeOv('tos-ov');}
});

/* ===== 公告 ===== */
async function loadAnnounce(){
  try{
    var r=await fetch(apiUrl('/api/site/doc?type=about&_='+Date.now()),{cache:'no-store'});
    if(!r.ok)return;
    var txt=await r.text();
    if(!txt||!txt.trim())return;
    S._announce=txt;
    var firstLine='';
    var lines=txt.split('\n');
    for(var i=0;i<lines.length;i++){
      var l=lines[i].trim();
      if(l){firstLine=l.replace(/^#+\s*/,'').replace(/^[*\->\s]+/,'').replace(/[*_`#]/g,'').trim();break;}
    }
    document.getElementById('announce-preview').textContent=firstLine||'查看公告详情';
    document.getElementById('announce-box').style.display='flex';
  }catch(e){}
}
function openAnnounce(){
  var md=S._announce||'';
  var box=document.getElementById('announce-content');
  box.innerHTML=(typeof marked!=='undefined')?marked.parse(md):esc(md).replace(/\n/g,'<br>');
  openOv('announce-ov');
}

/* ===== 我的资料 ===== */
function fillMe(){
  var u=S.user;if(!u)return;
  setAv('sb-av',u,'34px','34px','15px','8px');
  setAv('me-av',u,'64px','64px','28px','15px');
  document.getElementById('sb-name').textContent=u.username;
  document.getElementById('sb-id').textContent='ID: '+u.account_id;
  document.getElementById('me-name').textContent=u.username;
  document.getElementById('me-sub').textContent='@'+u.account_id;
  document.getElementById('me-bio').textContent=u.bio?u.bio:'这个人很懒，什么都没留下～';
  document.getElementById('me-gender').textContent=gLabel(u.gender);
  document.getElementById('me-loc').textContent=((u.country||'')+' '+(u.region||'')).trim()||'未设置';
  document.getElementById('me-email').textContent=u.email||'-';
  document.getElementById('me-aid').textContent=u.account_id;
  document.getElementById('me-cat').textContent=u.created_at?fmtD(u.created_at):'-';
}
function openEdit(){
  var u=S.user;
  document.getElementById('eu').value=u.username||'';
  document.getElementById('eid').value=u.account_id||'';
  document.getElementById('ebio').value=u.bio||'';
  setGenderField('eg','eg-custom',u.gender);
  document.getElementById('ec').value=u.country||'';
  document.getElementById('er').value=u.region||'';
  S._editAvatar=u.avatar||'';
  avEl(document.getElementById('edit-av'),{avatar:S._editAvatar,gender:u.gender},'64px','64px','28px','15px');
  openOv('edit-ov');
}
async function uploadAvatar(file){
  if(!file)return;
  if(file.size>32*1024*1024){toast('图片不能超过32MB');return;}
  var task=UF.start(file,'个人头像');
  try{
    task.setStage('正在压缩头像…',8);
    var small=await compressAvatar(file);
    var totalSz=(small&&small.size)||file.size||0;
    task.setStage('开始上传 ('+UF.fmtBytes(totalSz)+')…',10);
    var url=await uploadToImgbb(small,'avatar.jpg',function(p){
      if(p.phase==='upload')task.setUploadProgress(p.loaded,p.total,p.ratio);
      else if(p.phase==='processing')task.startServerProcessing('服务器转存图床中…');
    });
    if(!url){task.fail('头像上传失败');toast('头像上传失败');return;}
    S._editAvatar=url;
    avEl(document.getElementById('edit-av'),{avatar:S._editAvatar},'64px','64px','28px','15px');
    task.done('头像已上传');
    toast('头像已上传，保存后生效');
  }catch(e){task.fail('头像上传失败');toast('头像上传失败');}
}
async function saveMe(){
  if(!genderInputValid('eg','eg-custom')){toast('请填写自定义性别');return;}
  var payload={
    username:v('eu'),
    account_id:v('eid'),
    bio:v('ebio'),
    avatar:S._editAvatar||'',
    gender:readGender('eg','eg-custom'),
    country:v('ec'),region:v('er')
  };
  var btn=document.getElementById('save-btn');btn.disabled=true;
  var d=await call('/api/me','PUT',payload);
  btn.disabled=false;
  if(d.error){toast(d.error);return;}
  S.user=d;try{localStorage.setItem('chat_usr',JSON.stringify(d));}catch(e){}
  fillMe();closeOv('edit-ov');toast('资料已更新');
  loadChats();loadFriends();
}

/* ===== 标签切换 ===== */
function switchTab(t){
  S.tab=t;
  ['chats','contacts','moments','me'].forEach(function(x){
    var on=x===t;
    var v = document.getElementById('v-'+x);
    if(v){
      v.style.display=on?'flex':'none';
      v.classList.toggle('on',on);
    }
    var ni=document.getElementById('n-'+x);if(ni)ni.classList.toggle('on',on);
    var mn=document.getElementById('mn-'+x);if(mn)mn.classList.toggle('on',on);
  });
  if(t==='moments'){ loadMoments(); }
  syncChatOpen();
  placeNavIndicator(true);
  if(window.BGB)BGB.sync();          /* 页面背景按当前页面换成对应的烘焙图 */
  if(window.LQ)LQ.kick(900);
}

/* 手机端：进入聊天页时隐藏底部导航（给 <html> 加 chat-open，样式见 style.css 末尾） */
function syncChatOpen(){
  var ach=document.getElementById('ach');
  var on=mob()&&S.tab==='chats'&&!!S.cur&&!!ach&&ach.classList.contains('on');
  var root=document.documentElement;
  var prev=root.classList.contains('chat-open');
  if(prev!==on){
    root.classList.toggle('chat-open',on);
    if(on){if(window.LQI)LQI.kick(300,true);}
    else{if(window.LQ)LQ.kick(300,true);}
  }
}
window.addEventListener('resize',function(){syncChatOpen();});

/* ===== 底部弹丸：iOS 26 风格的滑动气泡指示器 =====
   v5.2：气泡不再靠变量缓存，而是每次从 DOM 里取，并清除多余的副本（防止出现「消息」处残留一个旧气泡）；
         滑动改用 Web Animations 驱动，结束后再强制校准一次位置。 */
var _navPrevIdx=-1,_navSettle=0;
function getNavInd(nav){
  var list=nav.querySelectorAll('.mob-nav-ind');
  for(var i=1;i<list.length;i++)list[i].parentNode.removeChild(list[i]);   /* 只保留 1 个 */
  var ind=list[0];
  if(!ind){
    ind=document.createElement('div');ind.className='mob-nav-ind';ind.innerHTML='<i></i>';
    nav.insertBefore(ind,nav.firstChild);
  }
  return ind;
}
var _navDragging=false;
function placeNavIndicator(animate,fromX){
  if(_navDragging)return;                       /* 手指拖动气泡时，位置由拖动逻辑控制 */
  var nav=document.getElementById('mob-nav');if(!nav)return;
  var on=nav.querySelector('.mni.on');
  var onW=on?on.offsetWidth:0;
  if(!on||!onW)return;                          /* 导航不可见（桌面端 / 聊天页）时跳过 */
  var ind=getNavInd(nav),items=nav.querySelectorAll('.mni');
  var idx=Array.prototype.indexOf.call(items,on);
  /* 集中完成所有布局读取，避免读写交错触发强制回流 */
  var tx=on.offsetLeft,ty=on.offsetTop,onH=on.offsetHeight;
  var oldX=null;
  if(typeof fromX==='number'){oldX=fromX;}
  else if(animate&&_navPrevIdx>=0&&idx!==_navPrevIdx){
    var r=ind.getBoundingClientRect(),nr=nav.getBoundingClientRect();
    oldX=r.left-nr.left-(nav.clientLeft||0);     /* 动画起点 = 气泡此刻所在位置（即使上一次动画还没播完） */
  }
  if(ind.getAnimations)ind.getAnimations().forEach(function(a){a.cancel();});
  if(ind.firstChild&&ind.firstChild.getAnimations)ind.firstChild.getAnimations().forEach(function(a){a.cancel();});
  ind.style.width=onW+'px';
  ind.style.height=onH+'px';
  ind.style.transform='translate3d('+tx+'px,'+ty+'px,0)';
  if(oldX!==null&&ind.animate){
    ind.animate(
      [{transform:'translate3d('+oldX+'px,'+ty+'px,0)'},{transform:'translate3d('+tx+'px,'+ty+'px,0)'}],
      {duration:520,easing:'cubic-bezier(.3,1.3,.45,1)'});
    /* 移动途中气泡被「拉长」再回弹，距离越远拉得越长 */
    var span=Math.abs(idx-_navPrevIdx),sx=1+Math.min(.16*span+.1,.5);
    if(ind.firstChild&&ind.firstChild.animate)ind.firstChild.animate(
      [{transform:'scale(1,1)'},{transform:'scale('+sx+',.9)',offset:.4},{transform:'scale(1,1)'}],
      {duration:520,easing:'cubic-bezier(.3,1.2,.5,1)'});
  }
  _navPrevIdx=idx;
  if(window.LQ&&(animate||oldX!==null))LQ.kick(660);
  /* 动画结束后无动画地再校准一次，保证最终位置绝对正确 */
  clearTimeout(_navSettle);
  if(animate)_navSettle=setTimeout(function(){placeNavIndicator(false);},620);
}
(function(){
  var nav=document.getElementById('mob-nav');
  if(nav&&window.ResizeObserver)new ResizeObserver(function(){placeNavIndicator(false);}).observe(nav);
  window.addEventListener('resize',function(){placeNavIndicator(false);});
  placeNavIndicator(false);
})();

/* ===== 气泡随拖随动切换页面 =====
   在底部栏按下并左右滑动（超过 6px）即刻进入拖动，无需长按等待：
   气泡跟着手指实时左右移动并轻微放大，经过哪个标签就实时切到哪个页面；
   松手后气泡回弹吸附到当前页面的标签上。轻点标签切换页面的行为不变。 */
(function(){
  var nav=document.getElementById('mob-nav');if(!nav)return;
  var DRAG_PX=6;
  var pid=null,sx=0,sy=0,pressed=false,grabDX=0,curLeft=0,suppressUntil=0,downInd=null,downOnInd=false;
  var dragInd=null,dragItems=null,dragCenters=null,dragNavLeft=0,dragMinL=0,dragMaxL=0,dragTop=0,dragW=0;

  function tabOf(el){return el.id.replace('mn-','');}
  function vib(n){try{if(navigator.vibrate)navigator.vibrate(n);}catch(e){}}

  function onDown(e){
    if(pressed)return;
    if(e.pointerType==='mouse'&&e.button!==0)return;
    var ind=nav.querySelector('.mob-nav-ind');if(!ind||!ind.offsetWidth)return;
    var r=ind.getBoundingClientRect();
    pressed=true;pid=e.pointerId;sx=e.clientX;sy=e.clientY;
    downInd=ind;
    downOnInd=(e.clientX>=r.left&&e.clientX<=r.right&&e.clientY>=r.top&&e.clientY<=r.bottom);
    window.addEventListener('pointermove',onMove,true);
    window.addEventListener('pointerup',onUp,true);
    window.addEventListener('pointercancel',onUp,true);
  }
  function startDrag(ind){
    var r=ind.getBoundingClientRect(),nr=nav.getBoundingClientRect();
    var items=nav.querySelectorAll('.mni');
    _navDragging=true;
    clearTimeout(_navSettle);
    if(ind.getAnimations)ind.getAnimations().forEach(function(a){a.cancel();});
    if(ind.firstChild&&ind.firstChild.getAnimations)ind.firstChild.getAnimations().forEach(function(a){a.cancel();});
    /* 拖动开始时一次性缓存底栏与各标签坐标，拖动过程中零 DOM 查询、零强制回流 */
    dragInd=ind;
    dragItems=items;
    dragNavLeft=nr.left+(nav.clientLeft||0);
    dragW=ind.offsetWidth;
    dragMinL=items.length?items[0].offsetLeft:0;
    dragMaxL=items.length?items[items.length-1].offsetLeft:0;
    dragTop=items.length?items[0].offsetTop:0;
    dragCenters=[];
    for(var i=0;i<items.length;i++)dragCenters.push(items[i].offsetLeft+items[i].offsetWidth/2);
    ind.classList.add('dragging');
    grabDX=downOnInd?(sx-r.left):(dragW/2);
    curLeft=r.left-dragNavLeft;
    if(window.LQ)LQ.kick(320);
    vib(8);
  }
  function updateDrag(clientX){
    if(!dragInd||!dragItems||!dragItems.length)return;
    var left=clientX-dragNavLeft-grabDX;
    left=Math.max(dragMinL,Math.min(dragMaxL,left));
    curLeft=left;
    dragInd.style.transform='translate3d('+left+'px,'+dragTop+'px,0)';
    if(window.LQ)LQ.kick(160);
    /* 找出离气泡中心最近的标签；变化时实时切换页面 */
    var c=left+dragW/2,best=0,bd=1e9;
    for(var i=0;i<dragCenters.length;i++){
      var d=Math.abs(dragCenters[i]-c);
      if(d<bd){bd=d;best=i;}
    }
    if(!dragItems[best].classList.contains('on')){
      switchTab(tabOf(dragItems[best]));
      _navPrevIdx=best;
      vib(6);
    }
  }
  function onMove(e){
    if(e.pointerId!==pid)return;
    if(!_navDragging){
      var dx=Math.abs(e.clientX-sx),dy=Math.abs(e.clientY-sy);
      if(dx<DRAG_PX){
        if(dy>14&&dy>dx*1.5)cleanup();                   /* 明显竖向滑离底栏：放弃本次手势 */
        return;
      }
      if(!downInd||!downInd.offsetWidth){cleanup();return;}
      startDrag(downInd);
    }
    e.preventDefault();
    updateDrag(e.clientX);
  }
  function cleanup(){
    pressed=false;pid=null;downInd=null;downOnInd=false;dragInd=null;dragItems=null;dragCenters=null;
    window.removeEventListener('pointermove',onMove,true);
    window.removeEventListener('pointerup',onUp,true);
    window.removeEventListener('pointercancel',onUp,true);
  }
  function onUp(e){
    if(e.pointerId!==pid)return;
    var wasDrag=_navDragging;
    var ind=dragInd||nav.querySelector('.mob-nav-ind');
    cleanup();
    if(!wasDrag)return;                                  /* 普通点按：交给原来的 click 处理 */
    _navDragging=false;
    suppressUntil=Date.now()+400;                        /* 拖动结束后吞掉紧随其后的 click，避免误切页 */
    if(ind)ind.classList.remove('dragging');
    placeNavIndicator(true,curLeft);                     /* 从松手位置弹回当前页对应的标签 */
  }

  nav.addEventListener('pointerdown',onDown);
  nav.addEventListener('click',function(e){
    if(Date.now()<suppressUntil){e.stopPropagation();e.preventDefault();}
  },true);
  nav.addEventListener('contextmenu',function(e){e.preventDefault();});   /* 拖动/按住不弹系统菜单 */
})();

/* ===== 会话列表（提速：缓存秒开 + 请求节流 + 分页渲染） ===== */
async function loadChats(force){
    var box=document.getElementById('clist');
    /* 先用本地缓存秒开，再后台静默刷新 */
    var cached=CACHE.get('chats');
    if(cached&&Array.isArray(cached)&&cached.length&&!S.chats.length&&!force){
        chatSeenSync(cached);S.chats=cached;renderChats();
    }
    /* 3 秒内的重复触发（SSE sync / visibilitychange）合并成窗口结束后的一次补刷：
       既避免弱网下请求排队，又不会像以前那样把“刚收到的新消息”直接丢掉（旧实现里列表预览会停留在旧状态） */
    var now=Date.now();
    if(!force&&now-_lastChatsFetch<3000){
        if(!_lcTimer)_lcTimer=setTimeout(function(){_lcTimer=0;loadChats(true);},3000-(now-_lastChatsFetch)+30);
        return;
    }
    _lastChatsFetch=now;
    var d=await call('/api/chats');
    if(d.error){
        /* 已有数据显示时不因偶发错误清空列表 */
        if(!S.chats.length&&box)box.innerHTML='<div class="empty-s"><div class="ei">⚠️</div><p>'+esc(d.error)+'</p></div>';
        return;
    }
    if(!Array.isArray(d)){
        if(!S.chats.length&&box)box.innerHTML='<div class="empty-s"><p>加载失败，请刷新重试</p></div>';
        return;
    }
    chatSeenSync(d);S.chats=d;CACHE.set('chats',d);renderChats();
}
/* ===== 会话排序用的“时间” =====
   有聊天记录 → 最后一条消息的时间；还没聊过天（刚加的好友 / 刚进的群）→ 「添加时间」。
   这样新好友和别的会话放在同一条时间线上：先加的好友会被后来聊天的人顶下去，而不是一直挂在最上面。
   添加时间优先用接口给的字段（/api/chats 的 friend_since：成为好友的时间；群是 joined_at）；
   接口没给（旧后端）才退回「本机第一次看到这个会话的时间」（存 localStorage，秒） */
var CHAT_SEEN=null, CHAT_SEEN_K='';
function chatSeenKey(){return 'ilyk_chat_seen_'+((window.S&&S.user&&S.user.id)||0);}
function chatSeenLoad(){
  var k=chatSeenKey();
  if(CHAT_SEEN&&CHAT_SEEN_K===k)return CHAT_SEEN;      /* 换账号 / 登录信息刚就绪时按新账号重新读，不会串号 */
  CHAT_SEEN_K=k;
  try{CHAT_SEEN=JSON.parse(localStorage.getItem(k)||'{}')||{};}catch(e){CHAT_SEEN={};}
  return CHAT_SEEN;
}
function chatUid(c){return (c.type==='group'?'g':'u')+(c.type==='group'?c.gid:c.id);}
/* 登记新出现的“无消息会话”的时间；已经有消息 / 已经不在列表里的记录顺手清掉，避免越存越多 */
function chatSeenSync(list){
  if(!Array.isArray(list))return;
  var m=chatSeenLoad(),now=Math.floor(Date.now()/1000),alive={},changed=false;
  list.forEach(function(c){
    var k=chatUid(c);
    if(c.last_message_time||chatServerAdded(c)){return;}      /* 有消息 / 服务器已给出添加时间：不需要本机兜底记录 */
    alive[k]=1;
    if(!m[k]){m[k]=now;changed=true;}
  });
  Object.keys(m).forEach(function(k){if(!alive[k]){delete m[k];changed=true;}});
  if(changed){try{localStorage.setItem(chatSeenKey(),JSON.stringify(m));}catch(e){}}
}
function chatServerAdded(c){
  var f=c.friend_since||c.friendship_at||c.friend_added_at||c.added_at||c.accepted_at||c.joined_at;
  return f>0?+f:0;
}
function chatAddedTime(c){
  return chatServerAdded(c)||chatSeenLoad()[chatUid(c)]||0;
}
function chatTime(c){return c.last_message_time||chatAddedTime(c)||0;}
function renderChats(){
  var box=document.getElementById('clist'),kw=(document.getElementById('csearch').value||'').toLowerCase();
  var list=S.chats;
  if(kw){
    /* 搜索范围：名称（含备注）/ 账号ID / 全拼 / 拼音首字母；群聊按群名匹配 */
    list=list.filter(function(c){
      var name=(c.remark&&c.remark.trim())?c.remark.trim():c.username;
      var py=friPinyin(name);
      var groupPy=friPinyin(c.username||'');
      return name.toLowerCase().indexOf(kw)>=0
        ||(c.username||'').toLowerCase().indexOf(kw)>=0
        ||(c.account_id||'').toLowerCase().indexOf(kw)>=0
        ||(py.full&&py.full.indexOf(kw)>=0)
        ||(py.ini&&py.ini.indexOf(kw)>=0)
        ||(groupPy.full&&groupPy.full.indexOf(kw)>=0)
        ||(groupPy.ini&&groupPy.ini.indexOf(kw)>=0);
    });
  }
  if(!list.length){
    box.innerHTML='<div class="empty-s"><div class="ei">💬</div><p>'+(kw?'没有匹配的会话':'暂无会话')+'</p></div>';
    return;
  }
  /* 排序规则：
     1) 置顶会话永远在最前
     2) 其余按「最近活动时间」倒序：有消息 = 最后一条消息的时间；还没聊过天（刚加的好友）= 添加时间。
        所以刚加的好友会在顶部，但你之后和别人聊天，对方会顶上来、新好友被挤到下一位；
        一次加了很多好友也不会永远霸占顶部——只要聊过天的人就会排到没聊过的前面
     3) 时间相同时再按 created_at 倒序，保证顺序稳定 */
  list.sort(function(a,b){
      var pa=a.pinned?1:0, pb=b.pinned?1:0;
      if(pa!==pb) return pb-pa;
      var d=chatTime(b)-chatTime(a);
      if(d) return d;
      return (b.created_at||0)-(a.created_at||0);
  });
  /* 分页渲染：首屏只渲染前 10 条，其余点"加载更多"，会话多时不再一次性卡顿 */
  var total=list.length;
  if(!kw&&total>SHOW_N.chats)list=list.slice(0,(S.chatsShown||SHOW_N.chats));
  var html=list.map(function(c){
    var av=c.type==='group' ?'<div style="'+gAvSty('44px','44px','18px','11px')+'">'+gInit(c.username)+'</div>' :(function(){var a=avS(c,'44px','44px','18px','10px');return'<div style="'+a.sty+'">'+a.em+'</div>';})();
    var time=c.last_message_time?fmtT(c.last_message_time):'';
    var prev=c.last_message?esc(isImgMsg(c.last_message)?'[图片]':c.last_message):(c.type==='group'?'群聊':'暂无消息');
    var flags=(c.pinned?'📌 ':'')+(c.muted?'🔕 ':'');
    return'<div class="ci'+(c.pinned?' pinned':'')+'" data-type="'+c.type+'" data-id="'+(c.type==='group'?c.gid:c.id)+'">'+av+
      '<div class="info"><div class="cn">'+flags+esc(c.type==='group'?c.username:dispName(c))+(c.type==='group'?' <span style="font-size:10px;color:var(--txt3)">👥</span>':'')+'</div>'+
      '<div class="cp">'+prev+'</div></div>'+
              '<div class="ct">'+time+'</div></div>';
          }).join('');
          if(!kw&&total>SHOW_N.chats&&(S.chatsShown||SHOW_N.chats)<total){
              html+='<div class="lmbtn"><button id="load-more-chats">加载更多（还有 '+(total-(S.chatsShown||SHOW_N.chats))+' 个会话）</button></div>';
          }
          box.innerHTML=html;
      }


/* ===== 好友 / 申请 / 邀请（提速：缓存秒开 + 请求节流 + 分页渲染） ===== */
async function loadFriends(force){
    var box=document.getElementById('fri-list');
    /* 先用本地缓存秒开，再后台静默刷新 */
    var cached=CACHE.get('friends');
    if(cached&&Array.isArray(cached)&&cached.length&&!S.friends.length&&!force){
        S.friends=cached;renderFriends();
    }
    var now=Date.now();
    if(!force&&now-_lastFriendsFetch<3000)return;
    _lastFriendsFetch=now;
    var d=await call('/api/friends');
    if(d.error){
        if(!S.friends.length&&box)box.innerHTML='<div class="empty-s"><div class="ei">⚠️</div><p>'+esc(d.error)+'</p></div>';
        return;
    }
    if(Array.isArray(d)){S.friends=d;CACHE.set('friends',d);renderFriends();}
}
/* ===== 拼音辅助：全拼 / 首字母（依赖 pinyin-pro，未加载时自动降级；带内存缓存避免反复计算） ===== */
var _pyCache={};
function friPinyin(name){
  if(!window.pinyin||!name)return{full:'',ini:''};
  if(_pyCache[name])return _pyCache[name];
  try{
    var r={
      full:pinyin(name,{toneType:'none',type:'array'}).join('').toLowerCase(),
      ini:pinyin(name,{pattern:'first',type:'array'}).join('').toLowerCase()
    };
    _pyCache[name]=r;
    return r;
  }catch(e){return{full:'',ini:''};}
}
/* 分组字母：优先取拼音首字母，非 A-Z 归入 # */
function friGroupKey(name){
  var py=friPinyin(name);
  var c=(py.ini?py.ini.charAt(0):(name||' ').charAt(0)).toUpperCase();
  return(c>='A'&&c<='Z')?c:'#';
}
function renderFriends(){
  var box=document.getElementById('fri-list');
  var kwEl=document.getElementById('fsearch');
  var kw=kwEl?(kwEl.value||'').trim().toLowerCase():'';
  var list=S.friends;
  /* 搜索过滤：中文名 / 备注名 / 账号ID / 全拼 / 拼音首字母 */
  if(kw){
    list=list.filter(function(f){
      var name=((f.remark||'').trim()||f.username);
      var py=friPinyin(name);
      return name.toLowerCase().indexOf(kw)>=0
        ||(f.username||'').toLowerCase().indexOf(kw)>=0
        ||(f.account_id||'').toLowerCase().indexOf(kw)>=0
        ||(py.full&&py.full.indexOf(kw)>=0)
        ||(py.ini&&py.ini.indexOf(kw)>=0);
    });
  }
  if(!list.length){
    box.innerHTML='<div class="empty-s"><div class="ei">👥</div><p>'+(kw?'没有匹配的好友':'还没有好友')+'</p></div>';
    return;
  }
  var sorted=list.slice().sort(function(a,b){
      var an=(a.remark||'').trim()||a.username, bn=(b.remark||'').trim()||b.username;
      try{
          return an.localeCompare(bn,'zh-CN-u-co-pinyin');
      }
      catch(e){
          return an.localeCompare(bn);
      }
  });
  /* 分页渲染：好友多于 10 个时首屏只渲染前 10 个，其余点"加载更多" */
  var total=sorted.length;
  if(!kw&&total>SHOW_N.friends)sorted=sorted.slice(0,(S.friendsShown||SHOW_N.friends));
  var html='',lastKey='';
  sorted.forEach(function(f){
    var name=(f.remark||'').trim()||f.username;
    var key=friGroupKey(name);
    if(key!==lastKey){lastKey=key;html+='<div class="fri-sec">'+key+'</div>';}
    var a=avS(f,'42px','42px','18px','10px');
    html+='<div class="fri">'+
      '<div data-uid="'+f.id+'" style="'+a.sty+';cursor:pointer">'+a.em+'</div>'+
      '<div class="fri-info" data-uid="'+f.id+'"><div class="fri-name">'+esc(dispName(f))+'</div>'+
      '<div class="fri-sub">@'+esc(f.account_id)+'</div></div>'+
      '<div class="fri-btns">'+
        '<button class="bmsg" data-chat="'+f.id+'">发消息</button>'+
        '<button class="bmsg fri-more-btn" data-more="'+f.id+'">更多 ▾</button>'+
        '<div class="fri-menu" id="fri-menu-'+f.id+'">'+
          '<button class="fri-menu-item" data-remark="'+f.id+'">✏️ 修改备注</button>'+
          '<button class="fri-menu-item" data-moments="'+f.id+'">🌐 查看朋友圈</button>'+
          '<button class="fri-menu-item" data-del="'+f.id+'">🗑️ 删除好友</button>'+
          '<button class="fri-menu-item danger" data-block="'+f.id+'">🚫 拉黑</button>'+
        '</div>'+
              '</div></div>';
          });
          if(!kw&&total>SHOW_N.friends&&(S.friendsShown||SHOW_N.friends)<total){
              html+='<div class="lmbtn"><button id="load-more-friends">加载更多（还有 '+(total-(S.friendsShown||SHOW_N.friends))+' 位好友）</button></div>';
          }
          box.innerHTML=html;
      }



async function loadReqs(){
  var d=await call('/api/friends/requests');
  if(d.error)return;
  if(Array.isArray(d)){S.reqs=d;renderReqs();updateBadge();}
}
function renderReqs(){
  var sec=document.getElementById('req-sec'),box=document.getElementById('req-list');
  if(!S.reqs.length){sec.style.display='none';return;}
  sec.style.display='block';
  box.innerHTML=S.reqs.map(function(r){
    var a=avS(r,'42px','42px','18px','10px');
    return'<div class="fri"><div data-uid="'+r.user_id+'" style="'+a.sty+';cursor:pointer">'+a.em+'</div>'+
      '<div class="fri-info" data-uid="'+r.user_id+'"><div class="fri-name">'+esc(r.username)+'</div>'+
      '<div class="fri-sub">@'+esc(r.account_id)+'</div></div>'+
      '<div><button class="bacc" data-acc="'+r.id+'">接受</button>'+
      '<button class="brej" data-rej="'+r.id+'">拒绝</button></div></div>';
  }).join('');
}
async function loadGInvites(){
  var d=await call('/api/groups/invites');
  if(d.error)return;
  if(Array.isArray(d)){S.ginvites=d;renderGInvites();updateBadge();}
}
function renderGInvites(){
  var sec=document.getElementById('ginvite-sec'),box=document.getElementById('ginvite-list');
  if(!S.ginvites.length){sec.style.display='none';return;}
  sec.style.display='block';
  box.innerHTML=S.ginvites.map(function(g){
    return'<div class="fri"><div style="'+gAvSty('42px','42px','18px','10px')+'">'+gInit(g.group_name)+'</div>'+
      '<div class="fri-info"><div class="fri-name">'+esc(g.group_name)+'</div>'+
      '<div class="fri-sub">'+esc(g.inviter_name)+' 邀请你加入</div></div>'+
      '<div><button class="bacc" data-ginv-acc="'+g.gid+'">接受</button>'+
      '<button class="brej" data-ginv-rej="'+g.gid+'">拒绝</button></div></div>';
  }).join('');
}
function updateBadge(){
  var n=(S.reqs?S.reqs.length:0)+(S.ginvites?S.ginvites.length:0);
  ['sb-badge','mn-badge'].forEach(function(id){
    var el=document.getElementById(id);if(!el)return;
    el.style.display=n>0?'':'none';el.textContent=n;
  });
}
async function respondReq(id,action){
  var d=await call('/api/friends/requests/'+id,'PUT',{action:action});
  if(d.error){toast(d.error);return;}
  toast(action==='accept'?'已接受':'已拒绝');
  loadReqs();loadFriends();loadChats();
}
async function respondGInvite(gid,action){
  var d=await call('/api/groups/'+gid+'/respond','POST',{action:action});
  if(d.error){toast(d.error);return;}
  toast(action==='accept'?'已加入群聊':'已拒绝');
  loadGInvites();loadChats();
}

/* ===== 搜索 / 添加好友 ===== */
async function searchUser(){
  var q=v('suid');if(!q){toast('请输入账号ID');return;}
  var d=await call('/api/users/search?q='+encodeURIComponent(q));
  var card=document.getElementById('src-card');
  if(d.error){card.classList.remove('on');toast(d.error);return;}
  S.srch=d;
  setAv('src-av',d,'40px','40px','18px','9px');
  document.getElementById('src-name').textContent=d.username;
  document.getElementById('src-iid').textContent='@'+d.account_id;
  var btn=document.getElementById('src-btn');
  var fs=d.friendship;
  if(d.blocked){btn.textContent='已拉黑';btn.disabled=true;}
  else if(fs&&fs.status==='accepted'){btn.textContent='已是好友';btn.disabled=true;}
  else if(fs&&fs.status==='pending'){btn.textContent='待处理';btn.disabled=true;}
  else{btn.textContent='添加好友';btn.disabled=false;}
  document.getElementById('src-av').onclick=function(){showProfile(d.id);};
  card.classList.add('on');
}
/* ===== 拉黑 / 删除好友 ===== */
async function loadBlocked(){
  var d=await call('/api/friends/blocked');
  if(d.error)return;
  S.blocked=Array.isArray(d)?d:[];
  renderBlocked();
}
function renderBlocked(){
  var sec=document.getElementById('blocked-sec'),box=document.getElementById('blocked-list');
  if(!sec||!box)return;
  if(!S.blocked||!S.blocked.length){sec.style.display='none';return;}
  sec.style.display='block';
  box.innerHTML=S.blocked.map(function(b){
    var a=avS(b,'42px','42px','18px','10px');
    return'<div class="fri"><div style="'+a.sty+';filter:grayscale(1)">'+a.em+'</div>'+
    '<div class="fri-info"><div class="fri-name">'+esc(b.username)+'</div>'+
    '<div class="fri-sub">@'+esc(b.account_id)+'</div></div>'+
    '<button class="bacc" data-unblock="'+b.id+'">解除拉黑</button></div>';
  }).join('');
}
async function blockFriend(uid){
  var f=S.friends.find(function(x){return x.id===uid;});
  if(!confirm('确定拉黑 '+(f?f.username:'该好友')+' 吗？\n拉黑后将删除好友关系，且不再接受 TA 的好友申请。'))return;
  var d=await call('/api/friends/block','POST',{target_id:uid});
  if(d.error){toast(d.error);return;}
  toast('已拉黑');
  if(S.cur&&S.cur.id===uid)backToList();
  loadFriends();loadBlocked();loadChats();
}
async function deleteFriend(uid){
  var f=S.friends.find(function(x){return x.id===uid;});
  if(!confirm('确定删除好友 '+(f?f.username:'该用户')+' 吗？删除后将从通讯录移除。'))return;
  var d=await call('/api/friends/'+uid,'DELETE');
  if(d.error){toast(d.error);return;}
  toast('已删除好友');
  if(S.cur&&S.cur.id===uid)backToList();
  loadFriends();loadChats();
}
async function unblockFriend(uid){
  var d=await call('/api/friends/block/'+uid,'DELETE');
  if(d.error){toast(d.error);return;}
  toast('已解除拉黑，对方现在可以重新申请好友');
  loadBlocked();
}
async function addFriend(uid){
  var d=await call('/api/friends/request','POST',{target_id:uid});
  if(d.error){toast(d.error);return;}
  toast(d.auto_accepted?'已添加为好友':'好友申请已发送');
  document.getElementById('src-card').classList.remove('on');
  loadFriends();loadChats();
}

/* ===== 朋友圈 ===== */
var S_Moments = { data: [], pg: 1, pubImgs: [], bg: '' };

/* ====== 朋友圈背景图 ====== */
async function applyMomentCover(){
  var d = await call('/api/moments/bg');
  var bg = (d && !d.error) ? (d.bg || '') : '';
  S_Moments.bg = bg;
  var cover = document.getElementById('moment-cover');
  var img = document.getElementById('moment-cover-img');
  if(!cover) return;
  if(bg){
      img.classList.remove('ok');img.classList.add('ph-img');
      img.onload=function(){this.classList.add('ok');};
      img.src = apiUrl('/api/proxy/image?url=' + encodeURIComponent(fixUrl(bg)));
      cover.style.display = 'block';
  } else {
    cover.style.display = 'none';
    img.src = '';
  }
}
async function uploadMomentCover(file){
  if(!file) return;
  if(file.size > 32*1024*1024){ toast('图片不能超过32MB'); return; }
  var task = UF.start(file, '朋友圈背景');
  try{
    task.setStage('正在压缩优化图片…', 8);
    var small = await compressImage(file);
    var totalSz = (small && small.size) || file.size || 0;
    task.setStage('开始上传 (' + UF.fmtBytes(totalSz) + ')…', 10);
    var url = await uploadToImgbb(small, (small && small.name) || 'cover.jpg', function(p){
      if(p.phase === 'upload') task.setUploadProgress(p.loaded, p.total, p.ratio);
      else if(p.phase === 'processing') task.startServerProcessing('服务器转存图床中…');
    });
    if(!url){ task.fail('背景上传失败'); toast('背景上传失败'); return; }
    task.setStage('正在应用背景…', 96);
    var res = await call('/api/moments/bg', 'PUT', {bg: url});
    if(res.error){ task.fail(res.error); toast(res.error); return; }
    S_Moments.bg = url;
    applyMomentCover();
    if(document.getElementById('user-moments-ov').classList.contains('on')) applyUserMomentCover();
    task.done('背景已更新');
    toast('背景已更新');
  }catch(e){ task.fail('背景上传失败'); toast('背景上传失败'); }
}
async function removeMomentCover(){
  var d = await call('/api/moments/bg', 'PUT', {bg: ''});
  if(d.error){ toast(d.error); return; }
  S_Moments.bg = '';
  applyMomentCover();
  toast('背景已移除');
}
async function applyUserMomentCover(){
  var cover = document.getElementById('um-cover');
  var img = document.getElementById('um-cover-img');
  var btn = document.getElementById('um-cover-change');
  var setBtn = document.getElementById('um-cover-set');
  var hint = document.getElementById('um-hint');
  if(!cover) return;
  var isSelf = (UM.uid === S.user.id);
  var d = await call('/api/moments/bg?user_id=' + UM.uid);
  var bg = (d && !d.error) ? (d.bg || '') : '';
  if(bg){
      img.classList.remove('ok');img.classList.add('ph-img');
      img.onload=function(){this.classList.add('ok');};
      img.src = apiUrl('/api/proxy/image?url=' + encodeURIComponent(fixUrl(bg)));
      cover.style.display = 'block';
  } else {
    cover.style.display = 'none';
    img.src = '';
  }
  btn.style.display = (isSelf && bg) ? 'flex' : 'none';
  if(setBtn) setBtn.style.display = isSelf ? '' : 'none';
  if(hint) hint.style.display = isSelf ? 'flex' : 'none';
}
async function loadMoments(append){
    if(!append){
        S_Moments.pg = 1;
        applyMomentCover();
        /* 先用本地缓存秒开朋友圈，再后台静默刷新（已有渲染数据时不重复重建 DOM，避免切页动画卡顿） */
        if(!S_Moments.data.length){
            var cm=CACHE.get('moments');
            if(cm&&Array.isArray(cm.data)&&cm.data.length){
                S_Moments.data=cm.data;S_Moments.hasMore=cm.hasMore;
                try{renderMoments();}catch(e){console.error('朋友圈缓存渲染失败',e);}
            }
        }
    }
    var d = await call('/api/moments?page='+S_Moments.pg);
    var box = document.getElementById('moments-list');
    if(d.error){
        if(!append&&box&&!S_Moments.data.length)box.innerHTML='<div class="empty-s"><div class="ei">⚠️</div><p>'+esc(d.error)+'</p></div>';
        else toast(d.error);
        return;
    }
    if(!append) S_Moments.data = d;
    else S_Moments.data = S_Moments.data.concat(d);
    /* 服务端每页 20 条，返回满页说明可能还有更多 */
    S_Moments.hasMore = Array.isArray(d) && d.length >= 20;
    if(!append) CACHE.set('moments',{data:d,hasMore:S_Moments.hasMore});
    renderMoments();
}
function renderMoments(){
  var box = document.getElementById('moments-list');
  if(!S_Moments.data.length){ box.innerHTML='<div class="empty-s"><p>暂无朋友圈动态</p></div>'; return; }
  var html = S_Moments.data.map(function(m){
    var av = avS(m.user, '42px', '42px', '18px', '8px');
    var imgsHtml = '';
    if(m.images && m.images.length > 0) {
        imgsHtml = '<div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:8px;">' +
            m.images.map(function(it){ return momentImgHtml(it,80,80); }).join('') +
            '</div>';
    }

    var likesHtml = m.likes.length > 0 ? `<div class="moment-likes">♡ ${m.likes.map(esc).join(', ')}</div>` : '';
    var cmtsHtml = m.comments.map(c => {
      var delCmt = (c.user_id === S.user.id || m.user.id === S.user.id) ? ` <span style="color:#D32F2F;cursor:pointer;font-size:11px;margin-left:4px;" onclick="deleteMomentComment(${m.id}, ${c.id})">删除</span>` : '';
      var imgHtml = momentCommentImgHtml(c.image);
      var txtHtml = c.content ? esc(c.content) : '';
      return `<div class="moment-cmt"><span class="cname" style="cursor:pointer" onclick="showProfile(${c.user_id})">${esc(c.username)}</span>: ${txtHtml}${imgHtml}${delCmt}</div>`;
    }).join('');
    var interacts = (likesHtml || cmtsHtml) ? `<div class="moment-interacts">${likesHtml}${cmtsHtml}</div>` : '';
    var delBtn = m.user.id === S.user.id ? `<button class="moment-act-btn" style="color:#D32F2F" onclick="deleteMoment(${m.id})">删除</button>` : '';
    var editVisBtn = m.user.id === S.user.id ? `<button class="moment-act-btn" onclick="openEditMomentVis(${m.id})">修改范围</button>` : '';

    return `
    <div class="moment-card">
      <div class="moment-av" style="${av.sty};cursor:pointer" onclick="showProfile(${m.user.id})">${av.em}</div>
      <div class="moment-body">
        <div class="moment-name" style="cursor:pointer;display:inline-block;" onclick="showProfile(${m.user.id})">${esc(m.user.username)}</div>
        <div class="moment-txt">${renderBubble(m.content)}</div>
        ${imgsHtml}
        <div class="moment-time-row">
          <span>${fmtT(m.created_at)}</span>
          <div class="moment-acts">
          ${editVisBtn}
          ${delBtn}
          <button class="moment-act-btn" onclick="likeMoment(${m.id})">点赞</button>
          <button class="moment-act-btn" onclick="commentMoment(${m.id})">评论</button>
        </div>
        </div>
                ${interacts}
                </div>
                </div>`;
            }).join('');
            if(S_Moments.hasMore) html += '<div class="lmbtn"><button id="load-more-moments">加载更多</button></div>';
            box.innerHTML = html;
        }
window.viewMomentImgs = function(mid) {
  var m = S_Moments.data.find(x => x.id === mid);
  if(!m || !m.images.length) return;
  var e=normalizeImgEntry(m.images[0]);
  openImgView(
    apiUrl('/api/proxy/image?url='+encodeURIComponent(fixUrl(e.url))),
    0,
    e.thumb?apiUrl('/api/proxy/image?url='+encodeURIComponent(fixUrl(e.thumb))):''
  );
};
window.likeMoment = async function(mid){
  var d = await call('/api/moments/'+mid+'/like', 'POST');
  if(!d.error) loadMoments();
};
window.commentMoment = function(mid){
  S_Moments._cmtMid = mid;
  S_Moments._cmtImgs = [];
  document.getElementById('cmt-input').value = '';
  renderCmtImgs();
  openOv('cmt-ov');
  setTimeout(function(){ document.getElementById('cmt-input').focus(); }, 100);
};
window.renderCmtImgs = function() {
  var box = document.getElementById('cmt-img-preview-box');
  if(!S_Moments._cmtImgs || S_Moments._cmtImgs.length === 0){
    box.style.display = 'none';
    box.innerHTML = '';
    return;
  }
  box.style.display = 'flex';
  box.innerHTML = S_Moments._cmtImgs.map(function(item, i){
    var e=normalizeImgEntry(item);
    var disp=apiUrl('/api/proxy/image?url='+encodeURIComponent(e.thumb?fixUrl(e.thumb):imgThumb(e.url,'md')));
    return '<div style="position:relative;width:80px;height:80px;">'
      +'<img src="'+disp+'" style="width:100%;height:100%;border-radius:8px;object-fit:cover;">'
      +'<button onclick="removeCmtImg('+i+')" style="position:absolute;top:-6px;right:-6px;background:#E53935;color:#fff;border:none;border-radius:50%;width:20px;height:20px;cursor:pointer;font-size:12px;line-height:1;display:flex;align-items:center;justify-content:center;">✕</button>'
      +'</div>';
  }).join('');
};
window.removeCmtImg = function(i) {
  S_Moments._cmtImgs.splice(i, 1);
  renderCmtImgs();
  document.getElementById('cmt-file').value = '';
};
window.openEditMomentVis = function(mid) {
    var m = S_Moments.data.find(x => x.id === mid);
    if(!m) return;
    S_Moments._editVisMid = mid;
    document.getElementById('edit-vis-select').value = m.visibility || 'friends';
    var box = document.getElementById('edit-vis-targets');
    if(m.visibility === 'partial_allow' || m.visibility === 'partial_deny') {
        box.style.display = 'block';
    } else {
        box.style.display = 'none';
    }
    if (!S.friends || !S.friends.length) {
        box.innerHTML = '<div style="color:var(--txt3);text-align:center;padding:10px;font-size:13px;">暂无好友可选</div>';
    } else {
        var selected = m.target_users || [];
        box.innerHTML = '<div style="font-size:12px;color:var(--g);margin-bottom:8px;font-weight:bold;">✅ 请在下方勾选目标好友：</div>' + S.friends.map(function(f) {
            var chk = selected.includes(f.id) ? 'checked' : '';
            return '<label style="display:flex; align-items:center; gap:8px; padding:8px 4px; border-bottom:1px solid #EAECEF; cursor:pointer; font-size:13.5px; color:var(--txt);">' +
                   '<input type="checkbox" class="edit-vis-cb" value="'+f.id+'" '+chk+' style="width:16px;height:16px;flex-shrink:0;-webkit-appearance:checkbox;">' +
                   '<span style="flex:1;min-width:0;word-break:break-all;">'+esc(f.username)+'</span></label>';
        }).join('');
    }
    openOv('edit-moment-vis-ov');
};
window.saveMomentVis = async function() {
    var mid = S_Moments._editVisMid;
    var vis = document.getElementById('edit-vis-select').value;
    var targetUsers = [];
    if(vis === 'partial_allow' || vis === 'partial_deny') {
        targetUsers = Array.from(document.querySelectorAll('.edit-vis-cb:checked')).map(function(cb) { return parseInt(cb.value, 10); });
        if(targetUsers.length === 0) { toast('请至少选择一位好友'); return; }
    }
    var btn = document.getElementById('save-vis-btn');
    btn.disabled = true; btn.textContent = '保存中...';
    var d = await call('/api/moments/'+mid+'/visibility', 'PUT', { visibility: vis, target_users: targetUsers });
    btn.disabled = false; btn.textContent = '保 存';
    if(d.error) { toast(d.error); return; }
    toast('范围修改成功');
    closeOv('edit-moment-vis-ov');
    loadMoments();
};
window.deleteMoment = async function(mid){
  if(!confirm('确定删除这条动态吗？')) return;
  var d = await call('/api/moments/'+mid, 'DELETE');
  if(!d.error) loadMoments();
};
window.deleteMomentComment = async function(mid, cid){
  if(!confirm('确定删除这条评论吗？')) return;
  var d = await call('/api/moments/'+mid+'/comment/'+cid, 'DELETE');
  if(!d.error) loadMoments();
  if(document.getElementById('user-moments-ov').classList.contains('on'))loadUserMoments(false);
  if(document.getElementById('pinned-moments-ov').classList.contains('on'))loadPinnedMoments();
};

function openPubMoment(){
  S_Moments.pubImgs = [];
  document.getElementById('pub-text').value = '';
  document.getElementById('pub-visibility').value = 'friends';
  document.getElementById('pub-target-users-box').style.display = 'none';
  document.getElementById('pub-cap').value = '';
  loadCaptcha('pub');
  renderPubImgs();
  renderPubFriends();
  openOv('pub-moment-ov');
}
function renderPubFriends() {
  var box = document.getElementById('pub-target-users-box');
  if (!S.friends || !S.friends.length) {
    box.innerHTML = '<div style="color:var(--txt3);text-align:center;padding:10px;font-size:13px;">暂无好友可选</div>';
    return;
  }
  box.innerHTML = '<div style="font-size:12px;color:var(--g);margin-bottom:8px;font-weight:bold;">✅ 请在下方勾选目标好友：</div>' + S.friends.map(function(f) {
    return '<label style="display:flex; align-items:center; gap:8px; padding:8px 4px; border-bottom:1px solid #EAECEF; cursor:pointer; font-size:13.5px; color:var(--txt);">' +
           '<input type="checkbox" class="pub-friend-cb" value="'+f.id+'" style="width:16px;height:16px;flex-shrink:0;-webkit-appearance:checkbox;">' +
           '<span style="flex:1;min-width:0;word-break:break-all;">'+esc(f.username)+'</span></label>';
  }).join('');
}
function renderPubImgs(){
  var box = document.getElementById('pub-img-preview');
  box.innerHTML = S_Moments.pubImgs.map(function(item, i){
    var e=normalizeImgEntry(item);
    var disp=apiUrl('/api/proxy/image?url='+encodeURIComponent(e.thumb?fixUrl(e.thumb):imgThumb(e.url,'md')));
    return '<img src="'+disp+'" class="pub-img-item ph-img" onload="this.classList.add(\'ok\')" onclick="removePubImg('+i+')">';
  }).join('');
  if(S_Moments.pubImgs.length < 9){
    box.innerHTML += `<div id="pub-add-img" style="width:80px;height:80px;background:#F0F2F5;display:flex;align-items:center;justify-content:center;font-size:30px;color:#ccc;cursor:pointer;border-radius:8px;">+</div>`;
    document.getElementById('pub-add-img').onclick = function(){ document.getElementById('pub-file').click(); };
  }
}
window.removePubImg = function(i){ S_Moments.pubImgs.splice(i,1); renderPubImgs(); };

async function uploadPubImg(file,existingTask){
  if(file.size > 32*1024*1024) {
    if(existingTask)existingTask.fail('图片超过32MB');
    toast('图片不能超过32MB');
    return;
  }
  var cb=document.getElementById('pub-original');
  var original=!!(cb&&cb.checked);
  var task=existingTask||UF.start(file,'朋友圈图片');
  try{
    var res=await uploadWithThumb(file,original,task);
    if(res&&res.url){
      S_Moments.pubImgs.push({url:res.url,thumb:res.thumb});
      renderPubImgs();
      task.done('上传成功');
      toast('上传成功');
    } else { task.fail('上传失败'); toast('上传失败'); }
  }catch(e){ task.fail('上传失败'); toast('上传失败'); }
}

async function submitMoment(){
  var txt = document.getElementById('pub-text').value.trim();
  if(!txt && S_Moments.pubImgs.length === 0){ toast('内容不能为空'); return; }

  var cap = document.getElementById('pub-cap').value.trim();
  if(!cap){ toast('请输入图中验证码'); return; }

  var vis = document.getElementById('pub-visibility').value;
  var targetUsers = [];
  if(vis === 'partial_allow' || vis === 'partial_deny') {
    targetUsers = Array.from(document.querySelectorAll('.pub-friend-cb:checked')).map(function(cb) { return parseInt(cb.value, 10); });
    if(targetUsers.length === 0) { toast('请至少选择一位好友'); return; }
  }

  var btn = document.getElementById('pub-submit');
  btn.disabled = true; btn.textContent = '发表中...';
  var d = await call('/api/moments', 'POST', {
    content: txt, images: S_Moments.pubImgs,
    visibility: vis, target_users: targetUsers,
    captcha_token: CAP.pub, captcha_code: cap
  });
  btn.disabled = false; btn.textContent = '发表';

  if(d.error){
    toast(d.error);
    capReset('pub', 'pub-cap');
    return;
  }
  toast('发表成功');
  closeOv('pub-moment-ov');
  loadMoments();
}

/* ===== 个人卡片（全屏秒开版） ===== */
function pcFill(d){
  S.pcUser=d;
  setAv('pcard-av',d,'72px','72px','32px','16px');
  document.getElementById('pcard-name').textContent=d.username||'加载中…';
  document.getElementById('pcard-id').textContent=d.account_id?'@'+d.account_id:'';
  document.getElementById('pcard-bio').textContent=(d.bio!=null)?(d.bio?d.bio:'这个人很懒，什么都没留下～'):'加载中…';
  document.getElementById('pcard-gender').textContent=d.gender?gLabel(d.gender):'-';
  document.getElementById('pcard-loc').textContent=(d.country!=null)?(((d.country||'')+' '+(d.region||'')).trim()||'未设置'):'-';
  document.getElementById('pcard-reg').textContent=d.created_at?fmtD(d.created_at):'-';
  var act=document.getElementById('pcard-action'),cls=document.getElementById('pcard-close'),fs=d.friendship;
  var isSelf=S.user&&d.id===S.user.id;
  var isFriend=!!(fs&&fs.status==='accepted');
  /* 陌生人（尚无好友关系）也显示"添加好友"：扫个人二维码加好友等场景依赖此入口 */
  if(!d.id||isSelf||isFriend){act.style.display='none';}
  else if(fs&&fs.status==='pending'){act.style.display='';act.textContent='待处理';act.disabled=true;}
  else{act.style.display='';act.textContent='添加好友';act.disabled=false;}
  if(cls)cls.textContent=(isFriend&&!isSelf)?'发消息':'关闭';
}
function pcCacheUser(uid){
  var f=(S.friends||[]).find(function(x){return x.id===uid;});
  if(f)return f;
  var c=(S.chats||[]).find(function(x){return x.type==='private'&&x.id===uid;});
  if(c)return c;
  return null;
}
function showProfile(uid){
  S._pcSeq=(S._pcSeq||0)+1;
  var seq=S._pcSeq;
  openOv('profile-ov');
  var c=pcCacheUser(uid);
  if(c)pcFill({id:c.id,username:c.username,account_id:c.account_id,gender:c.gender,avatar:c.avatar,bio:c.bio||'',friendship:{status:'accepted'}});
  else pcFill({username:'加载中…'});
  call('/api/users/'+uid).then(function(d){
    if(seq!==S._pcSeq)return;
    if(d.error){ if(!c)closeOv('profile-ov'); toast(d.error); return; }
    if(document.getElementById('profile-ov').classList.contains('on')) pcFill(d);
  });
}

/* ===== 打开会话 ===== */
async function openPChat(friend){
    S.cur=friend;S.isGroup=false;S.pg=1;S.msgs=[];S.lastId=0;S.lastEventId=0;
    /* 会话切换序号 +1：迟到的旧会话请求会据此被丢弃，防止串台 */
    S._loadSeq=(S._loadSeq||0)+1;
    S.quote=null;renderQuoteBar();
    showChatUI(dispName(friend),'@'+friend.account_id,friend,false);
    /* 先渲染本地缓存的历史消息（秒开），再拉取最新数据覆盖 */
    var cm=CACHE.get(chatCacheKey());
    if(cm&&cm.msgs&&cm.msgs.length){
        S.msgs=cm.msgs;S.more=cm.more;S.lastId=cm.lastId||0;S.lastEventId=cm.lastEventId||0;
        renderMsgs(true);
    }else{
        /* 无缓存：立即清空上一个会话的内容并显示加载动画，避免看到旧对话 */
        showMsgLoading();
    }
    await loadMsgs(true);
    connectSSE();
}
async function openGChat(chat){
    S.cur=chat;S.isGroup=true;S.pg=1;S.msgs=[];S.lastId=0;S.lastEventId=0;
    /* 会话切换序号 +1：迟到的旧会话请求会据此被丢弃，防止串台 */
    S._loadSeq=(S._loadSeq||0)+1;
    S.quote=null;renderQuoteBar();
    showChatUI(chat.username,'群聊',null,true);
    /* 先渲染本地缓存的历史消息（秒开），再拉取最新数据覆盖 */
    var cm=CACHE.get(chatCacheKey());
    if(cm&&cm.msgs&&cm.msgs.length){
        S.msgs=cm.msgs;S.more=cm.more;S.lastId=cm.lastId||0;S.lastEventId=cm.lastEventId||0;
        renderMsgs(true);
    }else{
        /* 无缓存：立即清空上一个会话的内容并显示加载动画，避免看到旧对话 */
        showMsgLoading();
    }
    await loadMsgs(true);
    connectSSE();
}
function showChatUI(name,sub,user,isGroup){
    document.getElementById('cph').style.display='none';
    document.getElementById('ach').classList.add('on');
    document.getElementById('ch-name').textContent=name;
    document.getElementById('ch-sub').textContent=sub;
    var av=document.getElementById('ch-av');
    if(isGroup){av.innerHTML='';av.style.cssText=gAvSty('34px','34px','15px','8px');av.textContent=gInit(name);}
    else avEl(av,user,'34px','34px','15px','8px');
    closeOv('chat-set-ov');
    refreshChatFlagBtns();
    if(mob()){document.getElementById('cl-panel').classList.add('hide');document.getElementById('cpanel').classList.remove('hide');}
    syncChatOpen();
}
/* ===== 会话设置：置顶 / 免打扰 / 群信息 ===== */
function curFlagKey(){
    if(!S.cur)return null;
    return S.isGroup?{type:'group',id:S.cur.gid}:{type:'private',id:S.cur.id};
}
function refreshChatFlagBtns(){
 var gi=document.getElementById('cs-ginfo');
 if(gi)gi.style.display=S.isGroup?'flex':'none';
 var gq=document.getElementById('cs-gqr');
 if(gq)gq.style.display=S.isGroup?'flex':'none';
 var ri=document.getElementById('cs-remark');
 if(ri)ri.style.display=S.isGroup?'none':'flex';
 if(!S.cur)return;

    var ps=document.getElementById('cs-pin-state'),ms=document.getElementById('cs-mute-state');
    if(ps){ps.textContent=S.cur.pinned?'已开启':'关闭';ps.className='cs-state'+(S.cur.pinned?' on':'');}
    if(ms){ms.textContent=S.cur.muted?'已开启':'关闭';ms.className='cs-state'+(S.cur.muted?' on':'');}
}
function syncChatFlag(type,id,key,val){
    var c=(S.chats||[]).find(function(x){
        return x.type===type&&(type==='group'?x.gid:x.id)===id;
    });
    if(c)c[key]=val;
    if(S.cur){
        var cid=S.isGroup?S.cur.gid:S.cur.id;
        if(S.isGroup===(type==='group')&&cid===id)S.cur[key]=val;
    }
}
async function toggleChatPin(){
    var k=curFlagKey();if(!k)return;
    var d=await call('/api/chats/flag','POST',{type:k.type,id:k.id,flag:'pin'});
    if(d.error){toast(d.error);return;}
    syncChatFlag(k.type,k.id,'pinned',d.value);
    refreshChatFlagBtns();renderChats();
    toast(d.value?'已置顶':'已取消置顶');
}
async function toggleChatMute(){
    var k=curFlagKey();if(!k)return;
    var d=await call('/api/chats/flag','POST',{type:k.type,id:k.id,flag:'mute'});
    if(d.error){toast(d.error);return;}
    syncChatFlag(k.type,k.id,'muted',d.value);
    refreshChatFlagBtns();renderChats();
    toast(d.value?'已开启免打扰，将不再收到该会话的离线推送':'已关闭免打扰');
}

function backToList(){
  closeSSE();
  S.cur=null;
  S.quote=null;renderQuoteBar();

  document.getElementById('ach').classList.remove('on');
  document.getElementById('cph').style.display='flex';
  if(mob()){document.getElementById('cl-panel').classList.remove('hide');document.getElementById('cpanel').classList.add('hide');}
  syncChatOpen();
  connectSSE();
  loadChats();
}

/* ===== 消息加载 / 渲染 ===== */
async function loadMsgs(scroll){
    if(!S.cur)return;
    var seq=S._loadSeq||0;
    var path=S.isGroup?'/api/gmsgs/'+S.cur.gid+'/messages?page='+S.pg:'/api/messages/'+S.cur.id+'?page='+S.pg;
    var d=await call(path);
    /* 快速切换会话时，迟到的旧会话响应直接丢弃，防止把 A 的消息渲染进 B 的窗口 */
    if(seq!==(S._loadSeq||0)||!S.cur)return;
    if(d.error){
        /* 弱网失败时保留缓存内容，不清空已显示的消息 */
        if(!S.msgs.length)toast(d.error);
        return;
    }
    var arr=d.messages||[];
    if(S.pg===1){S.msgs=arr;}
    else{S.msgs=arr.concat(S.msgs);}
    S.more=d.has_more;
    if(arr.length){
        var maxId=Math.max.apply(null,arr.map(function(m){return m.id;}));
        if(maxId>S.lastId)S.lastId=maxId;
    }
    if(d.last_event_id&&d.last_event_id>S.lastEventId)S.lastEventId=d.last_event_id;
    /* 首页数据写入本地缓存：弱网/断网再次打开也能秒出历史消息 */
    if(S.pg===1){
        CACHE.set(chatCacheKey(),{msgs:S.msgs.slice(-60),more:S.more,lastId:S.lastId,lastEventId:S.lastEventId});
    }
    renderMsgs(scroll);
}
function renderMsg(m){
  var mine=m.sender_id===S.user.id;
  if(m.status==='recalled'){
    return'<div class="mt"><span>'+(mine?'你':'对方')+'撤回了一条消息</span></div>';
  }
  var content=m.status==='edited'&&m.edited_content?m.edited_content:m.content;
  var senderInfo=null;
  if(S.isGroup&&!mine){
    senderInfo=S.ginfo&&S.ginfo.members?S.ginfo.members.find(function(x){return x.id===m.sender_id;}):null;
  }
  var av;
  if(mine)av=avS(S.user,'28px','28px','13px','7px');
  else if(S.isGroup)av=avS(senderInfo||{gender:'undisclosed'},'28px','28px','13px','7px');
  else av=avS(S.cur,'28px','28px','13px','7px');
  var nameRow=(S.isGroup&&!mine)?'<div class="msender">'+esc(m.sender_name||(senderInfo&&senderInfo.username)||'')+'</div>':'';
  var canMod=mine&&!isImgMsg(content)&&m.status!=='recalled';
  var quoteBtn='<span class="msg-act" data-quote="'+m.id+'">引用</span>';
  var copyBtn='<span class="msg-act" data-copy="'+m.id+'">复制</span>';
  var modBtns=canMod?'<span class="msg-act" data-edit="'+m.id+'">编辑</span><span class="msg-act" data-recall="'+m.id+'">撤回</span>':'';
  var acts='<div class="msg-actions">'+quoteBtn+copyBtn+modBtns+'</div>';
  var edited=m.status==='edited'?'<span style="font-size:10px;opacity:.6;margin-left:4px">(已编辑)</span>':'';
  var quoteHtml='';
  if(m.quote){
    try{
      var q=(typeof m.quote==='string')?JSON.parse(m.quote):m.quote;
      if(q)quoteHtml='<div class="msg-quote"><b>'+esc(q.sender_name||'')+'</b>'+esc(q.content||'[图片]')+'</div>';
    }catch(e){}
  }
  return nameRow+'<div class="mwrap '+(mine?'s':'r')+'" data-mid="'+m.id+'">'+
    '<div class="mav" style="'+av.sty+'">'+av.em+'</div>'+
    '<div class="m-content"><div class="mb">'+quoteHtml+renderBubble(content)+edited+'</div>'+
    /* 乐观发送中的临时消息（_tmp）：气泡正下方显示“转圈 + 发送中…”，服务器确认后整条被真实消息替换，提示随之消失 */
    (m._tmp?'<div class="m-sending" role="status" aria-live="polite"><i class="m-sending-spin"></i>发送中…</div>':'')+
    acts+'</div></div>';
}
function appendMsg(m,isGroup){
    if(!S.cur)return;
    if(S.msgs.find(function(x){return x.id===m.id;}))return;
    var removedTmp=false;
    if(!m._tmp&&S.user&&m.sender_id===S.user.id){   /* 自己发的消息从 SSE 回来了：去掉对应的“发送中”占位，避免短暂重复 */
      var pi=S.msgs.findIndex(function(x){return x._tmp&&x.content===m.content;});
      if(pi>=0){S.msgs.splice(pi,1);removedTmp=true;}
    }
    var prevMsg=S.msgs.length?S.msgs[S.msgs.length-1]:null;
    S.msgs.push(m);
    if(m.id>S.lastId)S.lastId=m.id;
    CACHE.set(chatCacheKey(),{msgs:S.msgs.filter(function(x){return !x._tmp;}).slice(-60),more:S.more,lastId:S.lastId,lastEventId:S.lastEventId});
    var box=document.getElementById('cmsgs');
    var nearBottom=box.scrollHeight-box.scrollTop-box.clientHeight<120;
    /* 增量插入新消息：避免每次来一条新消息都重绘整个消息列表导致图片闪烁和长会话卡顿 */
    if(!removedTmp&&box&&!box.querySelector('.msgs-loading')&&(S.msgs.length===1||box.querySelector('.mwrap'))){
      var ts=parseInt(m.created_at,10)||0;
      var lastTs=prevMsg?(parseInt(prevMsg.created_at,10)||0):0;
      var frag='';
      if(!prevMsg||(ts-lastTs)>300){
        frag+='<div class="mt"><span data-mt-ts="'+ts+'" data-mt-base="'+fmtT(ts)+'">'+fmtT(ts)+'</span></div>';
      }
      frag+=renderMsg(m);
      box.insertAdjacentHTML('beforeend',frag);
    }else{
      renderMsgs(false);
    }
    if(nearBottom||m.sender_id===S.user.id)box.scrollTop=box.scrollHeight;
}
function applyMsgEvent(ev){
  var m=S.msgs.find(function(x){return x.id===ev.msg_id;});
  if(!m)return;
  if(ev.event_type==='recall'){m.status='recalled';}
  else if(ev.event_type==='edit'){m.status='edited';m.edited_content=ev.new_content;}
  renderMsgs(false);
}

/* ===== 复制消息文本 ===== */
/* 统一的剪贴板写入：优先 async clipboard（HTTPS / PWA 环境），
   不可用时回退到隐藏 textarea + execCommand，兼容老浏览器与内嵌 WebView */
function copyText(text,okTip){
  text=String(text==null?'':text);
  okTip=okTip||'已复制';
  var failTip='复制失败，请长按选择文字复制';
  function fallback(){
    try{
      var ta=document.createElement('textarea');
      ta.value=text;
      ta.setAttribute('readonly','');
      ta.style.cssText='position:fixed;top:0;left:0;width:1px;height:1px;padding:0;border:none;opacity:0;';
      document.body.appendChild(ta);
      try{ta.select();ta.setSelectionRange(0,text.length);}catch(e){}
      var ok=false;
      try{ok=document.execCommand('copy');}catch(e){ok=false;}
      try{document.body.removeChild(ta);}catch(e){}
      toast(ok?okTip:failTip);
    }catch(e){toast(failTip);}
  }
  if(navigator.clipboard&&window.isSecureContext&&typeof navigator.clipboard.writeText==='function'){
    navigator.clipboard.writeText(text).then(function(){toast(okTip);}).catch(fallback);
  }else{
    fallback();
  }
}
/* 复制某条消息：图片消息复制原始图片地址，文本消息复制文本（已编辑取最新内容） */
function copyMsg(mid){
  var m=(S.msgs||[]).find(function(x){return x.id===mid;});
  if(!m){toast('消息不存在');return;}
  if(m.status==='recalled'){toast('该消息已撤回，无法复制');return;}
  var c=(m.status==='edited'&&m.edited_content)?m.edited_content:m.content;
  if(isImgMsg(c)){
    var raw=fixUrl(parseImgContent(c).main);
    if(!raw){toast('图片地址为空');return;}
    copyText(raw,'图片地址已复制');
    return;
  }
  if(!c){toast('消息内容为空');return;}
  copyText(c);
}

/* ===== 消息引用 ===== */
S.quote = null;

function quoteSnippet(c){
  c = c || '';
  if (isImgMsg(c)) return '[图片]';
  return c.length > 100 ? c.slice(0, 100) + '…' : c;
}
function setQuote(m){
  if (!m || m.status === 'recalled') return;
  var name;
  if (S.isGroup) name = (m.sender_id === S.user.id) ? S.user.username : (m.sender_name || '群成员');
  else name = (m.sender_id === S.user.id) ? S.user.username : (S.cur ? S.cur.username : '');
  S.quote = { msg_id: m.id, sender_name: name, content: quoteSnippet(m.status === 'edited' && m.edited_content ? m.edited_content : m.content) };
  renderQuoteBar();
}
function clearQuote(){ S.quote = null; renderQuoteBar(); }
function renderQuoteBar(){
  var bar = document.getElementById('quote-bar');
  if (!bar) return;
  if (!S.quote){ bar.style.display = 'none'; return; }
  document.getElementById('quote-bar-title').textContent = '引用 ' + (S.quote.sender_name || '') + '：';
  document.getElementById('quote-bar-text').textContent = S.quote.content || '[图片]';
  bar.style.display = 'flex';
  document.getElementById('txta').focus();
}
(function(){ var _qc=document.getElementById('quote-cancel'); if(_qc) _qc.onclick = clearQuote; })();

/* ===== 发送消息 ===== */
function sameChat(c,g){
  if(!S.cur||!!S.isGroup!==!!g)return false;
  return g?S.cur.gid===c.gid:S.cur.id===c.id;
}
async function sendMsg(){
  var ta=document.getElementById('txta'),text=ta.value.trim();
  if(!text||!S.cur)return;
  ta.value='';ta.style.height='auto';
  var cur=S.cur,isG=S.isGroup;
  var q=S.quote;
  clearQuote();
  var path=isG?'/api/gmsgs/'+cur.gid+'/messages':'/api/messages/'+cur.id;
  /* 乐观显示：先把消息放进聊天窗口（半透明、不可操作），服务器确认后再换成真实消息。
     使用递增负 ID 避免同毫秒连发冲突 */
  S._tmpSeq=(S._tmpSeq||0)-1;
  var tmp={id:S._tmpSeq,_tmp:1,sender_id:S.user.id,content:text,status:'sent',quote:q,
           created_at:Math.floor(Date.now()/1000),sender_name:S.user.username};
  if(isG)tmp.group_id=cur.gid;else tmp.receiver_id=cur.id;
  appendMsg(tmp,isG);
  var d=await call(path,'POST',{content:text, quote_msg_id: q ? q.msg_id : 0});
  if(!sameChat(cur,isG)){                       /* 发送期间切换了会话：不要把消息插进别的会话（旧实现会插错） */
    if(!d.error)loadChats();
    return;
  }
  var ti=S.msgs.findIndex(function(x){return x._tmp&&x.id===tmp.id;});
  if(ti>=0)S.msgs.splice(ti,1);
  if(d.error){toast(d.error);ta.value=text;if(q){S.quote=q;renderQuoteBar();}renderMsgs(false);return;}
  var had=S.msgs.some(function(x){return x.id===d.id;});   /* SSE 可能比 POST 响应先到 */
  if(had){
    renderMsgs(false);
  }else{
    var tmpEl=document.querySelector('#cmsgs .mwrap[data-mid="'+tmp.id+'"]');
    if(tmpEl){
      S.msgs.push(d);
      if(d.id>S.lastId)S.lastId=d.id;
      CACHE.set(chatCacheKey(),{msgs:S.msgs.filter(function(x){return !x._tmp;}).slice(-60),more:S.more,lastId:S.lastId,lastEventId:S.lastEventId});
      tmpEl.outerHTML=renderMsg(d);
    }else{
      appendMsg(d,isG);
    }
  }
  loadChats();
}
/* ===== 客户端图片压缩：压到 1MB 以内（质量从 75% 起逐步微调），GIF/压缩失败自动回退原图。
   全程在用户浏览器 Canvas 中完成，服务器零消耗，还能节省上传带宽 ===== */
function compressImage(file){
  return new Promise(function(resolve){
    if(!file||file.type==='image/gif'){resolve(file);return;}
    var img=new Image(),url='';
    try{url=URL.createObjectURL(file);}catch(e){resolve(file);return;}
    var done=function(b){
      try{URL.revokeObjectURL(url);}catch(e2){}
      if(b&&b.size&&b.size<file.size){try{b.name=file.name;}catch(e3){}resolve(b);}
      else resolve(file);
    };
    img.onload=function(){
      try{
        var w=img.naturalWidth,h=img.naturalHeight;
        if(!w||!h){done(null);return;}
        var scale=Math.min(1,1600/Math.max(w,h));
        var cv=document.createElement('canvas');
        cv.width=Math.round(w*scale);cv.height=Math.round(h*scale);
        cv.getContext('2d').drawImage(img,0,0,cv.width,cv.height);
        var MAX=1024*1024,q=0.75;
        (function step(){
          cv.toBlob(function(b){
            if(!b){done(null);return;}
            if(b.size<=MAX||q<=0.45){done(b);return;}
            q-=0.1;step();
          },'image/jpeg',q);
        })();
      }catch(e){done(null);}
    };
    img.onerror=function(){done(null);};
    img.src=url;
  });
}
/* 私聊/群聊发图：支持单张/多张与 Ctrl+V 粘贴，先弹预览选择框（压缩图 / 原图） */
var _icPreviewUrls=[];
var _icMaxBatch=9;
function icClearPreviews(){
  _icPreviewUrls.forEach(function(u){try{URL.revokeObjectURL(u);}catch(e){}});
  _icPreviewUrls=[];
  var box=document.getElementById('ic-preview');
  if(box)box.innerHTML='';
}
function icCloseModal(){
  icClearPreviews();
  S._pendingImgFile=null;
  S._pendingImgFiles=[];
  closeOv('img-choice-ov');
}
function icRenderChoice(){
  var files=S._pendingImgFiles||[];
  if(!files.length){icCloseModal();return;}
  S._pendingImgFile=files[0];
  var titleEl=document.getElementById('ic-title');
  var box=document.getElementById('ic-preview');
  var fastBtn=document.getElementById('ic-fast');
  var rawBtn=document.getElementById('ic-raw');
  var fromPaste=!!S._pendingImgFromPaste;
  icClearPreviews();
  var n=files.length;
  var totalBytes=files.reduce(function(sum,f){return sum+(f.size||0);},0);
  if(titleEl){
    if(n===1)titleEl.textContent=fromPaste?'📋 发送粘贴的图片':'🖼️ 发送图片';
    else titleEl.textContent=(fromPaste?'📋 发送粘贴的 ':'🖼️ 发送 ')+n+' 张图片';
  }
  if(fastBtn)fastBtn.textContent=n===1?'⚡ 压缩图发送（推荐）':('⚡ 全部压缩发送（'+n+'张）');
  if(rawBtn)rawBtn.textContent=n===1?'📁 原图发送':('📁 全部原图发送（'+n+'张）');
  if(box){
    if(n===1){
      var f=files[0];
      var u='';
      try{u=URL.createObjectURL(f);_icPreviewUrls.push(u);}catch(e){}
      var nm=f.name||'图片';
      box.innerHTML='<div class="ic-single">'+
        (u?'<img src="'+esc(u)+'" alt="">':'')+
        '<div class="ic-meta">'+esc(nm)+' · '+UF.fmtBytes(f.size||0)+'</div>'+
      '</div>';
    }else{
      var html='<div class="ic-grid">';
      files.forEach(function(f,idx){
        var u='';
        try{u=URL.createObjectURL(f);_icPreviewUrls.push(u);}catch(e){}
        html+='<div class="ic-thumb">'+
          (u?'<img src="'+esc(u)+'" alt="">':'')+
          '<button type="button" class="ic-thumb-del" data-ic-del="'+idx+'" title="移除">×</button>'+
        '</div>';
      });
      html+='</div><div class="ic-grid-meta">共 '+n+' 张 · 总大小 '+UF.fmtBytes(totalBytes)+'（将按顺序依次发送）</div>';
      box.innerHTML=html;
    }
  }
}
function isImgFile(f){
  if(!f)return false;
  if(f.type&&f.type.indexOf('image/')===0)return true;
  return /\.(png|jpe?g|gif|webp|bmp|svg|heic|heif)$/i.test(f.name||'');
}
async function sendImg(input,opts){
  if(!input||!S.cur)return;
  var arr=Array.isArray(input)?input:(input instanceof FileList?Array.prototype.slice.call(input):[input]);
  var valid=[],skippedOversize=0,skippedType=0;
  arr.forEach(function(f){
    if(!isImgFile(f)){skippedType++;return;}
    if(f.size>32*1024*1024){skippedOversize++;return;}
    valid.push(f);
  });
  if(skippedOversize)toast('有 '+skippedOversize+' 张图片超过 32MB，已跳过');
  if(!valid.length){
    if(!skippedOversize&&skippedType)toast('请选择图片文件');
    return;
  }
  if(valid.length>_icMaxBatch){
    toast('单次最多发送 '+_icMaxBatch+' 张图片，已选取前 '+_icMaxBatch+' 张');
    valid=valid.slice(0,_icMaxBatch);
  }
  S._pendingImgFiles=valid;
  S._pendingImgFile=valid[0];
  S._pendingImgFromPaste=!!(opts&&opts.fromPaste);
  icRenderChoice();
  openOv('img-choice-ov');
}
async function doSendImgs(files,original){
  if(!files||!files.length||!S.cur)return;
  var cur=S.cur,isG=S.isGroup;
  var batch=files.slice();
  if(batch.length===1){
    await doSendImg(batch[0],original,null,cur,isG);
    return;
  }
  var label=original?'聊天原图':'聊天图片';
  var queued=batch.map(function(f){return {file:f,task:UF.queue(f,label)};});
  for(var i=0;i<queued.length;i++){
    await doSendImg(queued[i].file,original,queued[i].task,cur,isG);
  }
}
async function doSendImg(file,original,existingTask,targetCur,targetIsG){
  var cur=targetCur||S.cur;
  var isG=(typeof targetIsG==='boolean')?targetIsG:S.isGroup;
  if(!file||!cur)return;
  var label=original?'聊天原图':'聊天图片';
  var task=existingTask||UF.start(file,label);
  try{
    var res=await uploadWithThumb(file,original,task);
    if(!res||!res.url){task.fail('图片上传失败');toast('图片上传失败');return;}
    task.setStage('正在发送消息…',96);
    var content='[img]'+res.url+(res.thumb?('|'+res.thumb):'')+'[/img]';
    var path=isG?'/api/gmsgs/'+cur.gid+'/messages':'/api/messages/'+cur.id;
    var sd=await call(path,'POST',{content:content});
    if(sd.error){task.fail(sd.error);toast(sd.error);return;}
    task.done('图片已发送');
    if(sameChat(cur,isG))appendMsg(sd,isG);
    loadChats();
  }catch(e){
    task.fail('图片上传失败');
    toast('图片上传失败');
  }
}
async function recallMsg(mid){
  var path=S.isGroup?'/api/gmsgs/'+S.cur.gid+'/'+mid:'/api/messages/'+S.cur.id+'/'+mid;
  var d=await call(path,'DELETE');
  if(d.error){toast(d.error);return;}
  var m=S.msgs.find(function(x){return x.id===mid;});if(m)m.status='recalled';
  renderMsgs(false);loadChats();
}
function editMsg(mid){
  var m=S.msgs.find(function(x){return x.id===mid;});if(!m)return;
  var cur=m.status==='edited'&&m.edited_content?m.edited_content:m.content;
  S._editMsgId=mid;
  document.getElementById('editmsg-input').value=cur;
  openOv('editmsg-ov');
}
async function doEditMsg(){
  var mid=S._editMsgId;if(!mid||!S.cur)return;
  var m=S.msgs.find(function(x){return x.id===mid;});if(!m)return;
  var nv=document.getElementById('editmsg-input').value.trim();
  if(!nv){toast('内容不能为空');return;}
  var path=S.isGroup?'/api/gmsgs/'+S.cur.gid+'/'+mid:'/api/messages/'+S.cur.id+'/'+mid;
  var d=await call(path,'PUT',{content:nv});
  if(d.error){toast(d.error);return;}
  m.status='edited';m.edited_content=nv;renderMsgs(false);loadChats();
  closeOv('editmsg-ov');
}

/* ===== 大图查看 + 图片撤回 ===== */
/* ===== 大图查看器：默认缩略图秒开 + 点「查看原图」显示加载进度，100% 后无缝替换 ===== */
var IV={xhr:null,url:'',objUrl:'',pct:0,timer:null};
function ivReset(){
  if(IV.xhr){try{IV.xhr.abort();}catch(e){}IV.xhr=null;}
  if(IV.timer){clearInterval(IV.timer);IV.timer=null;}
  if(IV.objUrl){try{URL.revokeObjectURL(IV.objUrl);}catch(e){}IV.objUrl='';}
  var pb=document.getElementById('imgview-progress'),bar=document.getElementById('imgview-progress-bar'),ob=document.getElementById('imgview-orig');
  if(pb)pb.style.display='none';
  if(bar)bar.style.width='0%';
  if(ob){ob.style.display='';ob.textContent='🔍 查看原图';ob.disabled=false;}
  IV.pct=0;
}
function ivProgress(p){
  IV.pct=p;
  var pb=document.getElementById('imgview-progress'),bar=document.getElementById('imgview-progress-bar');
  if(!pb)return;
  pb.style.display='block';
  bar.style.width=Math.min(100,Math.round(p))+'%';
}
function ivFail(){
  if(IV.xhr){try{IV.xhr.abort();}catch(e){}IV.xhr=null;}
  if(IV.timer){clearInterval(IV.timer);IV.timer=null;}
  var ob=document.getElementById('imgview-orig');
  if(ob){ob.style.display='';ob.textContent='🔍 查看原图（点此重试）';ob.disabled=false;}
  /* 兜底：XHR 方式失败时，直接用 img 标签加载原图，保证一定能看到 */
  var iv=document.getElementById('imgview-img');
  iv.onload=function(){this.classList.add('ok');};
  iv.src=IV.url;
  toast('原图加载失败，已切换直接加载');
}
function ivLoadOriginal(){
  if(!IV.url||IV.xhr)return;
  var ob=document.getElementById('imgview-orig');
  ob.disabled=true;ob.textContent='原图加载中…';
  var iv=document.getElementById('imgview-img');
  iv.classList.remove('ok');iv.classList.add('ph-img');
  IV.pct=0;ivProgress(0);
  /* 服务器没返回总大小时，进度平滑爬升到 90% 兜底，完成瞬间跳 100% */
  IV.timer=setInterval(function(){if(IV.pct<90)ivProgress(IV.pct+(90-IV.pct)*0.08+0.5);},200);
  var xhr=new XMLHttpRequest();
  IV.xhr=xhr;
  try{
    xhr.open('GET',IV.url,true);
    xhr.responseType='blob';
    xhr.onprogress=function(e){
      if(e&&e.lengthComputable){
        if(IV.timer){clearInterval(IV.timer);IV.timer=null;}
        ivProgress(e.loaded/e.total*100);
      }
    };
    xhr.onload=function(){
      IV.xhr=null;
      if(IV.timer){clearInterval(IV.timer);IV.timer=null;}
      if(xhr.status>=200&&xhr.status<300&&xhr.response){
        var ct=(xhr.getResponseHeader('Content-Type')||'')+'';
        if(ct.indexOf('json')>-1||ct.indexOf('text/html')>-1){ivFail();return;}
        ivProgress(100);
        try{
          IV.objUrl=URL.createObjectURL(xhr.response);
          iv.onload=function(){this.classList.add('ok');};
          iv.src=IV.objUrl;
          ob.textContent='✓ 已显示原图';
          setTimeout(function(){var pb=document.getElementById('imgview-progress');if(pb)pb.style.display='none';},600);
        }catch(e){ivFail();}
      }else ivFail();
    };
    xhr.onerror=function(){IV.xhr=null;ivFail();};
    xhr.send();
  }catch(e){IV.xhr=null;ivFail();}
}
function openImgView(src,recallMid,thumbSrc){
  /* 站内代理地址不做协议补全，只有真正的裸图片地址才需要 fixUrl */
  if(String(src).indexOf('api.php')===-1) src=fixUrl(src);
  var iv=document.getElementById('imgview-img');
  var btn=document.getElementById('imgview-recall');
  if(recallMid){btn.style.display='';btn.dataset.mid=recallMid;}
  else{btn.style.display='none';btn.removeAttribute('data-mid');}
  openOv('imgview-ov');
  ivReset();
  IV.url=src;
  /* 默认显示 10KB 缩略图秒开（带转圈占位），点「查看原图」再加载高清图 */
  iv.classList.remove('ok');iv.classList.add('ph-img');
  iv.onload=function(){this.classList.add('ok');};
  iv.onerror=function(){this.classList.remove('ok');};
  var thumb=thumbSrc||src;
  if(!thumbSrc){
    /* 老消息没有缩略图：从代理地址里还原原始图片地址，转成 md 缩略图 */
    var mm=String(src).match(/url=([^&]+)/);
    if(mm){
      try{
        var raw=decodeURIComponent(mm[1]);
        var t=imgThumb(raw,'md');
        if(t&&t!==raw)thumb=apiUrl('/api/proxy/image?url='+encodeURIComponent(t));
      }catch(e){}
    }
  }
  iv.src=thumb;
}
async function ivSaveImage(){
  var btn=document.getElementById('imgview-save');
  var iv=document.getElementById('imgview-img');
  var target=IV.objUrl||IV.url||(iv&&iv.src)||'';
  if(!target){toast('暂无可保存的图片');return;}
  if(btn){btn.disabled=true;btn.textContent='保存中…';}
  var triggerDownload=function(href,ext){
    var a=document.createElement('a');
    a.href=href;
    a.download='iLykChat_'+Date.now()+'.'+(ext||'jpg');
    a.rel='noopener';
    document.body.appendChild(a);
    a.click();
    setTimeout(function(){if(a.parentNode)a.parentNode.removeChild(a);},200);
  };
  var extFromType=function(ct,url){
    ct=String(ct||'').toLowerCase();
    if(ct.indexOf('png')>-1)return 'png';
    if(ct.indexOf('webp')>-1)return 'webp';
    if(ct.indexOf('gif')>-1)return 'gif';
    if(ct.indexOf('bmp')>-1)return 'bmp';
    var m=String(url||'').match(/\.([a-z0-9]{2,5})(?:[?#]|$)/i);
    if(m&&/^(jpg|jpeg|png|webp|gif|bmp)$/i.test(m[1]))return m[1].toLowerCase()==='jpeg'?'jpg':m[1].toLowerCase();
    return 'jpg';
  };
  try{
    if(IV.objUrl){
      triggerDownload(IV.objUrl,extFromType('',IV.url));
      toast('已开始保存图片');
    }else if(/^data:image\//i.test(target)){
      triggerDownload(target,extFromType(target,''));
      toast('已开始保存图片');
    }else{
      var res=await fetch(target,{credentials:'same-origin'});
      if(!res.ok)throw new Error('HTTP '+res.status);
      var blob=await res.blob();
      var ct=blob.type||res.headers.get('Content-Type')||'';
      if(ct.indexOf('text/html')>-1||ct.indexOf('json')>-1)throw new Error('非图片响应');
      var u=URL.createObjectURL(blob);
      triggerDownload(u,extFromType(ct,target));
      setTimeout(function(){try{URL.revokeObjectURL(u);}catch(e){}},15000);
      toast('已开始保存图片');
    }
  }catch(e){
    try{window.open(IV.url||target,'_blank','noopener');toast('已在新页面打开，可长按或右键保存');}
    catch(e2){toast('保存失败，请长按图片保存');}
  }finally{
    if(btn){btn.disabled=false;btn.textContent='💾 保存图片';}
  }
}

/* ===== 群聊 ===== */
async function createGroup(){
  var name=v('gname');if(!name){toast('请填写群名称');return;}
  var d=await call('/api/groups','POST',{name:name});
  if(d.error){toast(d.error);return;}
  closeOv('cg-ov');document.getElementById('gname').value='';
  toast('群聊已创建，群ID: '+d.group_id);
  loadChats();
}
async function joinGroup(){
  var gid=v('sgid');if(!gid){toast('请输入群ID');return;}
  var d=await call('/api/groups/join','POST',{group_id:gid});
  if(d.error){toast(d.error);return;}
  document.getElementById('sgid').value='';
  toast(d.joined?'已加入群聊':'已提交申请，等待审核');
  loadChats();
}
async function openGroupInfo(){
  if(!S.cur||!S.isGroup)return;
  var d=await call('/api/groups/'+S.cur.gid);
  if(d.error){toast(d.error);return;}
  S.ginfo=d;
  document.getElementById('gi-name').textContent=d.name;
  document.getElementById('gi-gid').textContent=d.group_id;
  var canManage=d.my_role==='owner'||d.my_role==='admin';
  document.getElementById('gi-pending-btn').style.display=canManage?'':'none';
  document.getElementById('gi-members').innerHTML=(d.members||[]).map(function(mm){
    var a=avS(mm,'38px','38px','16px','9px');
    var canKick=canManage&&mm.role!=='owner'&&mm.id!==S.user.id&&!(d.my_role==='admin'&&mm.role==='admin');
    var roleBtn=d.my_role==='owner'&&mm.id!==S.user.id&&mm.role!=='owner'
      ?'<button class="gbtn" data-role-uid="'+mm.id+'" data-role="'+(mm.role==='admin'?'member':'admin')+'">'+(mm.role==='admin'?'取消管理':'设为管理')+'</button>':'';
    var kickBtn=canKick?'<button class="gbtn red" data-kick="'+mm.id+'">移除</button>':'';
    return'<div class="gmem"><div data-uid="'+mm.id+'" style="'+a.sty+';cursor:pointer">'+a.em+'</div>'+
      '<div class="gmem-info" data-uid="'+mm.id+'"><div class="gmem-name">'+esc(mm.username)+(mm.id===S.user.id?' (我)':'')+'</div>'+
      '<div class="gmem-role '+(RC[mm.role]||'')+'">'+(RL[mm.role]||'成员')+'</div></div>'+
      roleBtn+kickBtn+'</div>';
  }).join('');
  openOv('ginfo-ov');
}
async function openInviteFriends(){
  if(!S.ginfo)return;
  var memberIds=(S.ginfo.members||[]).map(function(m){return m.id;});
  var box=document.getElementById('ginv-list');
  var avail=S.friends.filter(function(f){return memberIds.indexOf(f.id)<0;});
  if(!avail.length){box.innerHTML='<div class="empty-s"><p>没有可邀请的好友</p></div>';}
  else box.innerHTML=avail.map(function(f){
    var a=avS(f,'38px','38px','16px','9px');
    return'<div class="fri" style="border-bottom:1px solid #F5F6F8"><div style="'+a.sty+'">'+a.em+'</div>'+
      '<div class="fri-info"><div class="fri-name">'+esc(f.username)+'</div>'+
      '<div class="fri-sub">@'+esc(f.account_id)+'</div></div>'+
      '<button class="bacc" data-invite="'+f.id+'">邀请</button></div>';
  }).join('');
  openOv('ginv-ov');
}
async function inviteFriend(uid){
  var d=await call('/api/groups/'+S.cur.gid+'/invite','POST',{user_id:uid});
  if(d.error){toast(d.error);return;}
  toast('邀请已发送');openInviteFriends();
}
async function openPending(){
  var d=await call('/api/groups/'+S.cur.gid+'/pending');
  if(d.error){toast(d.error);return;}
  var box=document.getElementById('gpend-list');
  if(!d.length){box.innerHTML='<div class="empty-s"><p>暂无待审核成员</p></div>';}
  else box.innerHTML=d.map(function(p){
    var a=avS(p,'38px','38px','16px','9px');
    return'<div class="fri"><div style="'+a.sty+'">'+a.em+'</div>'+
      '<div class="fri-info"><div class="fri-name">'+esc(p.username)+'</div>'+
      '<div class="fri-sub">@'+esc(p.account_id)+'</div></div>'+
      '<div><button class="bacc" data-approve="'+p.user_id+'">通过</button>'+
      '<button class="brej" data-reject="'+p.user_id+'">拒绝</button></div></div>';
  }).join('');
  openOv('gpend-ov');
}
async function approveMember(uid,action){
  var d=await call('/api/groups/'+S.cur.gid+'/approve','POST',{user_id:uid,action:action});
  if(d.error){toast(d.error);return;}
  toast(action==='accept'?'已通过':'已拒绝');openPending();loadChats();
}
async function setRole(uid,role){
  var d=await call('/api/groups/'+S.cur.gid+'/role','PUT',{user_id:uid,role:role});
  if(d.error){toast(d.error);return;}
  toast('已更新');openGroupInfo();
}
async function kickMember(uid){
  if(!confirm('确定移除该成员？'))return;
  var d=await call('/api/groups/'+S.cur.gid+'/members/'+uid,'DELETE');
  if(d.error){toast(d.error);return;}
  toast('已移除');openGroupInfo();
}
async function leaveGroup(){
  if(!confirm('确定退出该群聊？'))return;
  var d=await call('/api/groups/'+S.cur.gid+'/leave','POST');
  if(d.error){toast(d.error);return;}
  toast('已退出群聊');closeOv('ginfo-ov');backToList();loadChats();
}

/* ===== 点击会话项 ===== */
function onChatClick(type,id){
  if(type==='group'){
    var g=S.chats.find(function(c){return c.type==='group'&&c.gid===id;});
    if(g)openGChat(g);
  }else{
    var f=S.chats.find(function(c){return c.type==='private'&&c.id===id;})||
          S.friends.find(function(c){return c.id===id;});
    if(f)openPChat(f);
  }
}

/* ===== 事件绑定 ===== */
document.getElementById('tab-login').onclick=function(){aTab('login');};
document.getElementById('tab-reg').onclick=function(){aTab('reg');};
document.getElementById('btn-login').onclick=doLogin;
document.getElementById('btn-reg').onclick=doReg;
document.getElementById('lp').addEventListener('keydown',function(e){if(e.key==='Enter')doLogin();});
document.getElementById('la-cap').addEventListener('keydown',function(e){if(e.key==='Enter')doLogin();});
document.getElementById('ru-cap').addEventListener('keydown',function(e){if(e.key==='Enter')doReg();});
bindGenderToggle('rg','rg-custom');
bindGenderToggle('eg','eg-custom');

/* ===== 桌面端：侧边栏折叠/展开固定 + 单聊窗口放大 ===== */
function setChatMax(on){
  var root=document.documentElement;
  var next=!!on&&!mob();
  root.classList.toggle('chat-max',next);
  var btn=document.getElementById('chat-expand-btn');
  if(btn){
    btn.textContent=next?'🗗':'⛶';
    btn.title=next?'还原双栏会话视图':'放大聊天窗口';
  }
}
(function initDesktopLayoutControls(){
  var root=document.documentElement;
  var sb=document.getElementById('sidebar');
  var sbBtn=document.getElementById('sb-toggle-btn');
  var sbIco=document.getElementById('sb-toggle-ico');
  var sbTxt=document.getElementById('sb-toggle-txt');
  var syncSbPin=function(pinned){
    root.classList.toggle('sb-pinned',!!pinned);
    if(sbIco)sbIco.textContent=pinned?'«':'»';
    if(sbTxt)sbTxt.textContent=pinned?'收起侧栏':'固定展开';
    if(sbBtn)sbBtn.title=pinned?'收起侧边栏（悬停可临时展开）':'展开并固定侧边栏';
  };
  var initPinned=false;
  var sbOpenTimer=0,sbCloseTimer=0;
  var clearSbTimers=function(){
    if(sbOpenTimer){clearTimeout(sbOpenTimer);sbOpenTimer=0;}
    if(sbCloseTimer){clearTimeout(sbCloseTimer);sbCloseTimer=0;}
  };
  try{initPinned=localStorage.getItem('ilyk_sb_pinned')==='1';}catch(e){}
  syncSbPin(initPinned);
  if(sbBtn){
    sbBtn.onclick=function(e){
      e.stopPropagation();
      clearSbTimers();
      var next=!root.classList.contains('sb-pinned');
      syncSbPin(next);
      try{localStorage.setItem('ilyk_sb_pinned',next?'1':'0');}catch(err){}
      if(sb)sb.classList.remove('sb-hover-open');
    };
  }
  if(sb){
    sb.addEventListener('mouseenter',function(){
      if(mob()||root.classList.contains('sb-pinned'))return;
      if(sbCloseTimer){clearTimeout(sbCloseTimer);sbCloseTimer=0;}
      if(sb.classList.contains('sb-hover-open'))return;
      sbOpenTimer=setTimeout(function(){
        sbOpenTimer=0;
        if(!mob()&&!root.classList.contains('sb-pinned'))sb.classList.add('sb-hover-open');
      },180);
    });
    sb.addEventListener('mouseleave',function(){
      if(sbOpenTimer){clearTimeout(sbOpenTimer);sbOpenTimer=0;}
      if(!sb.classList.contains('sb-hover-open'))return;
      sbCloseTimer=setTimeout(function(){
        sbCloseTimer=0;
        sb.classList.remove('sb-hover-open');
      },120);
    });
  }
  var expBtn=document.getElementById('chat-expand-btn');
  if(expBtn){
    expBtn.onclick=function(e){
      e.stopPropagation();
      setChatMax(!root.classList.contains('chat-max'));
    };
  }
  window.addEventListener('resize',function(){
    if(mob()){
      clearSbTimers();
      if(sb)sb.classList.remove('sb-hover-open');
      if(root.classList.contains('chat-max'))setChatMax(false);
    }
  });
})();

document.getElementById('n-chats').onclick=function(){
  if(S.tab==='chats'&&document.documentElement.classList.contains('chat-max'))setChatMax(false);
  switchTab('chats');
};
document.getElementById('n-contacts').onclick=function(){switchTab('contacts');};
document.getElementById('n-moments').onclick=function(){switchTab('moments');};
document.getElementById('n-me').onclick=function(){switchTab('me');};
document.getElementById('mn-chats').onclick=function(){switchTab('chats');};
document.getElementById('mn-contacts').onclick=function(){switchTab('contacts');};
document.getElementById('mn-moments').onclick=function(){switchTab('moments');};
document.getElementById('mn-me').onclick=function(){switchTab('me');};
document.getElementById('sb-me-btn').onclick=function(){switchTab('me');};

document.getElementById('btn-open-pub').onclick=openPubMoment;
/* 朋友圈"加载更多"分页 */
document.getElementById('moments-list').addEventListener('click',function(e){
    var b=e.target.closest('#load-more-moments');
    if(b){b.textContent='加载中…';S_Moments.pg++;loadMoments(true);}
});
document.getElementById('pub-cancel').onclick=function(){
  closeOv('pub-moment-ov');
};
/* ===== 朋友圈背景图事件 ===== */
document.getElementById('btn-cover-set').onclick = function(){ document.getElementById('cover-file').click(); };
document.getElementById('btn-cover-change').onclick = function(){ document.getElementById('cover-file').click(); };
document.getElementById('btn-cover-remove').onclick = function(){
  if(confirm('确定移除朋友圈背景图吗？')) removeMomentCover();
};
document.getElementById('um-cover-change').onclick = function(){ document.getElementById('cover-file').click(); };
document.getElementById('um-cover-set').onclick = function(){ document.getElementById('cover-file').click(); };
document.getElementById('cover-file').onchange = function(e){
  if(e.target.files[0]) uploadMomentCover(e.target.files[0]);
  e.target.value = '';
};

function handlePubVisChange() {
  var v = document.getElementById('pub-visibility').value;
  document.getElementById('pub-target-users-box').style.display = (v === 'partial_allow' || v === 'partial_deny') ? 'block' : 'none';
  if(v === 'partial_allow' || v === 'partial_deny') renderPubFriends();
}
document.getElementById('pub-visibility').addEventListener('change', handlePubVisChange);
document.getElementById('pub-visibility').addEventListener('input', handlePubVisChange);
document.getElementById('pub-submit').onclick=submitMoment;
document.getElementById('pub-file').onchange=async function(e){
  var files = Array.prototype.slice.call(e.target.files || []);
  e.target.value='';
  if(!files.length) return;
  var remain = Math.max(0, 9 - S_Moments.pubImgs.length);
  var batch = files.slice(0, remain);
  if(!batch.length) return;
  var queued = batch.map(function(f){ return {file: f, task: UF.queue(f, '朋友圈图片')}; });
  for(var i=0; i<queued.length; i++){
    if(S_Moments.pubImgs.length >= 9){ queued[i].task.fail('最多9张图片'); continue; }
    await uploadPubImg(queued[i].file, queued[i].task);
  }
};

document.getElementById('edit-btn').onclick=openEdit;
document.getElementById('cancel-edit').onclick=function(){closeOv('edit-ov');};
document.getElementById('save-btn').onclick=saveMe;
document.getElementById('edit-av-btn').onclick=function(){document.getElementById('avatar-file').click();};
document.getElementById('avatar-file').onchange=function(e){
  if(e.target.files[0])uploadAvatar(e.target.files[0]);
  e.target.value='';
};
document.getElementById('logout-btn').onclick=doLogout;
document.getElementById('announce-box').onclick=openAnnounce;
document.getElementById('announce-close').onclick=function(){closeOv('announce-ov');};
document.getElementById('announce-ov').onclick=function(e){if(e.target===this)closeOv('announce-ov');};

(function(){
  var ct=0,ft=0;
  document.getElementById('csearch').addEventListener('input',function(){clearTimeout(ct);ct=setTimeout(renderChats,120);});
  document.getElementById('fsearch').addEventListener('input',function(){clearTimeout(ft);ft=setTimeout(renderFriends,120);});
})();
document.getElementById('back-btn').onclick=backToList;
document.getElementById('send-btn').onclick=sendMsg;
document.getElementById('txta').addEventListener('keydown',function(e){
  if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();sendMsg();}
});
document.getElementById('txta').addEventListener('input',function(){
  this.style.height='auto';this.style.height=Math.min(this.scrollHeight,100)+'px';
});
document.getElementById('upload-btn').onclick=function(){document.getElementById('img-file').click();};
document.getElementById('img-file').onchange=function(e){
  var files=Array.prototype.slice.call(e.target.files||[]);
  e.target.value='';
  if(files.length)sendImg(files);
};
/* ===== Ctrl+V 粘贴图片直发（单图/多图自动弹出发送选项与预览） ===== */
(function(){
  function extractPastedImages(cd){
    var imgs=[];
    if(!cd)return imgs;
    var items=cd.items;
    if(items&&items.length){
      for(var i=0;i<items.length;i++){
        var it=items[i];
        if(it&&it.kind==='file'&&it.type&&it.type.indexOf('image/')===0){
          var f=it.getAsFile();
          if(f)imgs.push(f);
        }
      }
    }
    if(!imgs.length&&cd.files&&cd.files.length){
      for(var j=0;j<cd.files.length;j++){
        if(isImgFile(cd.files[j]))imgs.push(cd.files[j]);
      }
    }
    return imgs;
  }
  function hasRichTextCopy(cd,target){
    if(!cd)return false;
    var isTextEl=target&&(target.tagName==='TEXTAREA'||target.tagName==='INPUT'||target.isContentEditable);
    if(!isTextEl)return false;
    var plain='';
    var hasHtml=false;
    try{plain=(cd.getData('text/plain')||'').trim();}catch(e){}
    if(cd.types){
      for(var i=0;i<cd.types.length;i++){
        if(cd.types[i]==='text/html'){hasHtml=true;break;}
      }
    }
    return !!plain&&hasHtml;
  }
  document.addEventListener('paste',function(e){
    if(!S.token)return;
    var cd=e.clipboardData||window.clipboardData;
    var imgs=extractPastedImages(cd);
    if(!imgs.length)return;
    if(hasRichTextCopy(cd,e.target))return;
    var aiOv=document.getElementById('ai-ov');
    if(aiOv&&aiOv.classList.contains('on')){
      e.preventDefault();
      aiUploadImg(imgs[0]);
      return;
    }
    /* 有其他弹窗打开时不要劫持粘贴事件 */
    if(document.querySelector('.ov.on'))return;
    if(S.tab==='chats'&&S.cur){
      e.preventDefault();
      sendImg(imgs,{fromPaste:true});
    }
  });
})();
document.getElementById('chat-set-btn').onclick=function(){ if(S.cur){refreshChatFlagBtns();openOv('chat-set-ov');} };
document.getElementById('cs-pin').onclick=toggleChatPin;
document.getElementById('cs-mute').onclick=toggleChatMute;
document.getElementById('cs-ginfo').onclick=function(){ closeOv('chat-set-ov'); openGroupInfo(); };
(function(){
  var gq=document.getElementById('cs-gqr');
  if(gq)gq.onclick=function(){ closeOv('chat-set-ov'); openGroupQr(); };
})();
/* ====== AI 对话 ====== */
/* ============================================================
   【ILYK_QR_V3 补丁②】右上角"＋"菜单绑定 + 扫一扫 + 我的二维码
   验证：打完补丁后在 app.js 里搜索 ILYK_QR_V3，能搜到才算写入成功
   ============================================================ */
(function(){
  var btn=document.getElementById('top-add-btn'),menu=document.getElementById('top-add-menu');
  if(!btn||!menu)return;
  btn.addEventListener('click',function(e){e.stopPropagation();menu.classList.toggle('on');});
  document.addEventListener('click',function(e){
    var t=e.target;
    if(t&&t.closest&&!t.closest('#top-add-wrap'))menu.classList.remove('on');
  });
  var acts={'ta-ai':function(){openAI();},'ta-scan':function(){openScan();},'ta-qr':function(){openMyQr();}};
  Object.keys(acts).forEach(function(id){
    var el=document.getElementById(id);
    if(el)el.addEventListener('click',function(){menu.classList.remove('on');acts[id]();});
  });
})();

/* ===== 站点根地址（兼容子目录部署）：拼接个人二维码链接用 ===== */
function siteBase(){
  var p=location.pathname.replace(/[^\/]*$/,'');
  return location.origin+p;
}

/* ===== 扫一扫（html5-qrcode，支持 QR / 条形码等常见码制；openMyQr / openScan 入口实现见文件末尾 ILYK_QR_V4） ===== */
var _scan=null,_scanOpening=false,_scanDone=false;
function startScan(tip){
  if(_scanOpening)return;
  _scanOpening=true;
  stopScan();
  var scanner;
  try{scanner=new Html5Qrcode('scan-reader');}
  catch(e){_scanOpening=false;tip.textContent='扫码初始化失败';return;}
  _scan=scanner;
  scanner.start(
    {facingMode:'environment'},
    {fps:10,qrbox:{width:220,height:220}},
    function(text){onScanSuccess(text);},
    function(){}
  ).then(function(){
    _scanOpening=false;
    tip.textContent='将二维码对准取景框';
  }).catch(function(err){
    _scanOpening=false;
    if(_scan===scanner)_scan=null;
    tip.textContent='无法访问摄像头：'+((err&&err.message)?err.message:'请检查权限（扫码需 HTTPS 环境）');
  });
}
function stopScan(){
  if(!_scan)return;
  var s=_scan;_scan=null;
  try{
    var p=s.stop();
    if(p&&p.then)p.then(function(){try{s.clear();}catch(e){}}).catch(function(){});
  }catch(e){}
}
function onScanSuccess(text){
  if(_scanDone)return;
  _scanDone=true;
  stopScan();
  closeOv('scan-ov');
  handleScanResult(String(text||'').trim());
}
function handleScanResult(text){
  if(!text)return;
  /* 1) iLykChat 个人二维码（qr.php?id=xxx，不限域名）→ 弹出对方名片，可直接加好友 */
  var m=text.match(/qr\.php\?id=([a-z0-9_\-]+)/i);
  if(m){
    call('/api/users/search?q='+encodeURIComponent(m[1])).then(function(d){
      if(d.error){toast(d.error);return;}
      toast('扫码成功');
      showProfile(d.id);
    });
    return;
  }
  /* 1.5) iLykChat 群二维码（qr.php?gid=xxx）→ 确认后入群 */
  var gm=text.match(/qr\.php\?gid=([a-z0-9_\-]+)/i);
  if(gm){
    var grpId=gm[1].toLowerCase();
    if(confirm('邀请你加入群聊：'+grpId+'\n\n是否加入？')){
      call('/api/groups/join','POST',{group_id:grpId}).then(function(d){
        if(d.error){
          toast(d.error.indexOf('已在该群')>=0?'你已在该群中':d.error);
          loadChats();
          return;
        }
        toast('已加入群聊'+(d.group_name?'：'+d.group_name:''));
        loadChats();
      });
    }
    return;
  }
  /* 2) 网页链接 → 询问是否打开 */
  if(/^https?:\/\/\S+$/i.test(text)){
    if(confirm('扫描到链接：\n'+text+'\n\n是否打开？'))window.open(text,'_blank','noopener');
    return;
  }
  /* 3) 普通文本 → 询问是否复制 */
  if(confirm('扫描到内容：\n'+text+'\n\n是否复制到剪贴板？')){
    if(navigator.clipboard)navigator.clipboard.writeText(text).then(function(){toast('已复制');}).catch(function(){toast(text);});
    else toast(text);
  }
}
/* 关闭扫一扫时停止摄像头并释放资源 */
(function(){
  var cb=document.getElementById('scan-close-btn'),ov=document.getElementById('scan-ov');
  function stopAndClose(){stopScan();closeOv('scan-ov');}
  if(cb)cb.onclick=stopAndClose;
  if(ov)ov.addEventListener('click',function(e){if(e.target===ov)stopAndClose();});
})();

var AI={msgs:[],pendingImg:'',streaming:false};
function openAI(){openOv('ai-ov');loadAImsgs();}
async function loadAImsgs(){
  var box=document.getElementById('ai-msgs');
  box.innerHTML='<div class="ldots"><span></span><span></span><span></span></div>';
  var d=await call('/api/ai/messages');
  if(Array.isArray(d)){AI.msgs=d;renderAImsgs(true);}
  else box.innerHTML='<div class="empty-s"><div class="ei">🤖</div><p>开始和 AI 聊天吧</p></div>';
}
function aiBubbleHtml(m){
  if(m.role==='assistant'){
    var c=m.content||'';
    var rendered=(typeof marked!=='undefined'&&c)?marked.parse(c):esc(c).replace(/\n/g,'<br>');
    var think=aiThinkHtml(m,false);
    var timeHtml=m.created_at?'<div class="ai-time">🕒 '+fmtBeijing(m.created_at)+'</div>':'';
    var ph=m._streaming?'正在等待AI响应……':'…';
    return '<div class="ai-row ai"><div class="ai-ava">🤖</div><div class="ai-bubble"'+(m._streaming?' id="ai-stream-bubble"':'')+'>'+think+(rendered||ph)+timeHtml+'</div></div>';
  }
  var av=avS(S.user,'30px','30px','15px','8px');
  var imgHtml=m.image?'<img class="ph-img" loading="lazy" decoding="async" src="'+apiUrl('/api/proxy/image?url='+encodeURIComponent(imgThumb(m.image,'md')))+'" onclick="openImgView(this.src)" onload="this.classList.add(\'ok\')">':'';
  var txt=m.content?esc(m.content):'';
  var editBtn=m.id?'<button class="ai-edit-btn" data-ai-edit="'+m.id+'" title="编辑并重新发送">✏️</button>':'';
  return '<div class="ai-row user"><div class="ai-ava" style="'+av.sty+'">'+av.em+'</div><div class="ai-bubble">'+txt+imgHtml+'</div>'+editBtn+'</div>';
}
function renderAImsgs(scroll){
  var box=document.getElementById('ai-msgs');
  if(!AI.msgs.length){box.innerHTML='<div class="empty-s"><div class="ei">🤖</div><p>开始和 AI 聊天吧</p></div>';return;}
  box.innerHTML=AI.msgs.map(function(m){
    if(m.role==='system')return '<div class="ai-divider">'+esc(m.content)+'</div>';
    return aiBubbleHtml(m);
  }).join('');
  if(scroll)box.scrollTop=box.scrollHeight;
}
var _streamRAF=null;
function updateStreamingBubble(m){
  if(_streamRAF)return;
  _streamRAF=requestAnimationFrame(function(){
    _streamRAF=null;
    var el=document.getElementById('ai-stream-bubble');if(!el)return;
    var c=m.content||'';
    var rendered=esc(c).replace(/\n/g,'<br>');
    var think=aiThinkHtml(m,true,true);
    el.innerHTML=think+(rendered||(m._thinking?'':'正在等待AI响应……'));
    var box=document.getElementById('ai-msgs');box.scrollTop=box.scrollHeight;
  });
}
async function aiNew(){
  var d=await call('/api/ai/new','POST');
  if(d&&d.label){AI.msgs.push({role:'system',content:d.label});renderAImsgs(true);}
}
async function aiUploadImg(file){
  if(!file)return;
  if(file.size>32*1024*1024){toast('图片不能超过32MB');return;}
  var task=UF.start(file,'AI 图片');
  try{
    task.setStage('开始上传 ('+UF.fmtBytes(file.size)+')…',10);
    var url=await uploadToImgbb(file,file.name||'image.jpg',function(p){
      if(p.phase==='upload')task.setUploadProgress(p.loaded,p.total,p.ratio);
      else if(p.phase==='processing')task.startServerProcessing('服务器转存图床中…');
    });
    if(!url){task.fail('图片上传失败');toast('图片上传失败');return;}
    AI.pendingImg=url;aiShowPending();task.done('图片已就绪');toast('图片已就绪');
  }catch(e){task.fail('图片上传失败');toast('图片上传失败');}
}
function aiShowPending(){
  var box=document.getElementById('ai-img-pending');
  if(!AI.pendingImg){box.style.display='none';box.innerHTML='';return;}
  box.style.display='block';
  box.innerHTML='<img src="'+apiUrl('/api/proxy/image?url='+encodeURIComponent(imgThumb(AI.pendingImg,'md')))+'"><button onclick="aiClearPending()">✕</button>';
}
function aiClearPending(){AI.pendingImg='';var box=document.getElementById('ai-img-pending');if(box){box.style.display='none';box.innerHTML='';}}
async function aiSend(){
  if(AI.streaming)return;
  var ta=document.getElementById('ai-txta'),text=ta.value.trim(),img=AI.pendingImg;
  if(!text&&!img)return;
  ta.value='';ta.style.height='auto';
  AI.msgs.push({role:'user',content:text,image:img});
  AI.pendingImg='';aiClearPending();
  renderAImsgs(true);
  await aiStream(text,img,0);
}
async function aiResend(editId,newText){
  if(AI.streaming)return;
  var idx=AI.msgs.findIndex(function(m){return m.id===editId;});
  if(idx<0)return;
  var oldImg=AI.msgs[idx].image||'';
  AI.msgs=AI.msgs.slice(0,idx);
  AI.msgs.push({role:'user',content:newText,image:oldImg});
  renderAImsgs(true);
  await aiStream(newText,oldImg,editId);
}
async function aiStream(text,img,editId){
  AI.streaming=true;
  AI.msgs.push({role:'assistant',content:'',reasoning:'',image:'',_streaming:true});
  renderAImsgs(true);
  var aiMsg=AI.msgs[AI.msgs.length-1];
  var thinkTimer=null;
  function stopThink(){
    if(aiMsg._thinking){
      aiMsg._thinking=false;
      aiMsg._thinkSeconds=(Date.now()-aiMsg._thinkStart)/1000;
    }
    if(thinkTimer){clearInterval(thinkTimer);thinkTimer=null;}
  }
  try{
    var payload={content:text,image:img};
    if(editId)payload.edit_id=editId;
    var resp=await fetch(API_BASE+'ai_chat.php',{
      method:'POST',
      headers:{'Content-Type':'application/json','Authorization':'Bearer '+S.token},
      body:JSON.stringify(payload)
    });
    var reader=resp.body.getReader(),dec=new TextDecoder(),buf='';
    while(true){
      var rd=await reader.read();
      if(rd.done)break;
      buf+=dec.decode(rd.value,{stream:true});
      var parts=buf.split('\n\n');buf=parts.pop();
      parts.forEach(function(p){
        var line=p.trim();
        if(line.indexOf('data:')!==0)return;
        var j=line.slice(5).trim();
        try{var o=JSON.parse(j);}catch(e){return;}
        if(o.reasoning){
          if(!aiMsg._thinking){
            aiMsg._thinking=true;aiMsg._thinkStart=Date.now();aiMsg._thinkSeconds=0;
            thinkTimer=setInterval(function(){
              if(!aiMsg._thinking)return;
              aiMsg._thinkSeconds=(Date.now()-aiMsg._thinkStart)/1000;
              updateStreamingBubble(aiMsg);
            },100);
          }
          aiMsg.reasoning=(aiMsg.reasoning||'')+o.reasoning;updateStreamingBubble(aiMsg);
        }
        if(o.delta){stopThink();aiMsg.content+=o.delta;updateStreamingBubble(aiMsg);}
        if(o.done){
          if(o.created_at)aiMsg.created_at=o.created_at;
          if(o.reasoning_seconds!=null)aiMsg.reasoning_seconds=o.reasoning_seconds;
        }
      });
    }
  }catch(e){if(!aiMsg.content)aiMsg.content='（出错了，请稍后重试）';}
  stopThink();
  if(aiMsg.reasoning_seconds!=null)aiMsg._thinkSeconds=parseFloat(aiMsg.reasoning_seconds);
  aiMsg._streaming=false;AI.streaming=false;renderAImsgs(true);
  aiSyncIds();
}
async function aiSyncIds(){
  var d=await call('/api/ai/messages');
  if(Array.isArray(d)&&d.length){AI.msgs=d;renderAImsgs(false);}
}
function aiEditMsg(id){
  var m=AI.msgs.find(function(x){return x.id===id;});if(!m)return;
  S._aiEditId=id;
  document.getElementById('ai-edit-input').value=m.content||'';
  openOv('ai-edit-ov');
}
async function aiClear(){
  if(AI.streaming){toast('请等待当前回复结束');return;}
  if(!confirm('确定清空全部 AI 对话历史吗？此操作不可恢复。'))return;
  try{
    await fetch(API_BASE+'ai_clear.php',{method:'POST',headers:{'Authorization':'Bearer '+S.token}});
  }catch(e){toast('清空失败');return;}
  AI.msgs=[];renderAImsgs(true);toast('历史已清空');
}
/* 原 AI 独立入口按钮已并入"＋"菜单；元素不存在时跳过绑定，避免脚本报错中断后续所有初始化 */
var _aiOpenBtn=document.getElementById('ai-open-btn');
if(_aiOpenBtn)_aiOpenBtn.onclick=openAI;
document.getElementById('ai-close-btn').onclick=function(){closeOv('ai-ov');};
document.getElementById('ai-new-btn').onclick=aiNew;
document.getElementById('ai-send-btn').onclick=aiSend;
document.getElementById('ai-txta').addEventListener('keydown',function(e){
  if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();aiSend();}
});
document.getElementById('ai-txta').addEventListener('input',function(){
  this.style.height='auto';this.style.height=Math.min(this.scrollHeight,100)+'px';
});
document.getElementById('ai-upload-btn').onclick=function(){document.getElementById('ai-img-file').click();};
document.getElementById('ai-img-file').onchange=function(e){
  if(e.target.files[0])aiUploadImg(e.target.files[0]);
  e.target.value='';
};
document.getElementById('ai-clear-btn').onclick=aiClear;
document.getElementById('ai-edit-cancel').onclick=function(){closeOv('ai-edit-ov');};
document.getElementById('ai-edit-save').onclick=function(){
  var nv=document.getElementById('ai-edit-input').value.trim();
  if(!nv){toast('内容不能为空');return;}
  closeOv('ai-edit-ov');
  aiResend(S._aiEditId,nv);
};
document.getElementById('ai-msgs').addEventListener('click',function(e){
  var ed=e.target.closest('[data-ai-edit]');
  if(ed)aiEditMsg(parseInt(ed.dataset.aiEdit,10));
});

/* 添加好友 / 群聊 标签 */
document.getElementById('addtab-friend').onclick=function(){
  S.atab='friend';
  this.classList.add('on');document.getElementById('addtab-group').classList.remove('on');
  document.getElementById('addp-friend').classList.add('on');
  document.getElementById('addp-group').classList.remove('on');
};
document.getElementById('addtab-group').onclick=function(){
  S.atab='group';
  this.classList.add('on');document.getElementById('addtab-friend').classList.remove('on');
  document.getElementById('addp-group').classList.add('on');
  document.getElementById('addp-friend').classList.remove('on');
};
document.getElementById('search-btn').onclick=searchUser;
document.getElementById('suid').addEventListener('keydown',function(e){if(e.key==='Enter')searchUser();});
document.getElementById('src-btn').onclick=function(){if(S.srch)addFriend(S.srch.id);};
document.getElementById('src-info-click').onclick=function(){if(S.srch)showProfile(S.srch.id);};
document.getElementById('join-group-btn').onclick=joinGroup;
document.getElementById('sgid').addEventListener('keydown',function(e){if(e.key==='Enter')joinGroup();});
document.getElementById('create-group-btn').onclick=function(){openOv('cg-ov');};
document.getElementById('cg-cancel').onclick=function(){closeOv('cg-ov');};
document.getElementById('cg-ok').onclick=createGroup;

document.getElementById('pcard-close').onclick=function(){
  var u=S.pcUser;
  closeOv('profile-ov');
  if(u&&u.id&&S.user&&u.id!==S.user.id&&u.friendship&&u.friendship.status==='accepted'){
    switchTab('chats');
    var f=S.chats.find(function(c){return c.type==='private'&&c.id===u.id;})||S.friends.find(function(x){return x.id===u.id;})||u;
    openPChat(f);
  }
};
document.getElementById('pcard-action').onclick=function(){if(S.pcUser){addFriend(S.pcUser.id);closeOv('profile-ov');}};

document.getElementById('ginfo-close').onclick=function(){closeOv('ginfo-ov');};
document.getElementById('gi-leave-btn').onclick=leaveGroup;
document.getElementById('gi-invite-btn').onclick=openInviteFriends;
document.getElementById('gi-pending-btn').onclick=openPending;
document.getElementById('gi-gid').onclick=function(){
  var t=this.textContent;
  if(navigator.clipboard)navigator.clipboard.writeText(t).then(function(){toast('群ID已复制');});
};
document.getElementById('ginv-cancel').onclick=function(){closeOv('ginv-ov');};
document.getElementById('gpend-close').onclick=function(){closeOv('gpend-ov');};
document.getElementById('gmem-close').onclick=function(){closeOv('gmem-ov');};
document.getElementById('editmsg-cancel').onclick=function(){closeOv('editmsg-ov');};
document.getElementById('editmsg-save').onclick=doEditMsg;

document.getElementById('cmt-file').onchange = async function(e) {
    var files = Array.prototype.slice.call(e.target.files || []);
    e.target.value = '';
    if(!files.length) return;
    var remain = Math.max(0, 9 - S_Moments._cmtImgs.length);
    var batch = files.slice(0, remain);
    if(!batch.length) return;
    var queued = batch.map(function(f){ return {file: f, task: UF.queue(f, '评论附图')}; });
    for(var i=0; i<queued.length; i++){
        var file = queued[i].file, task = queued[i].task;
        if(S_Moments._cmtImgs.length >= 9){ task.fail('最多9张图片'); continue; }
        if(file.size > 32*1024*1024) { task.fail('超过32MB被跳过'); toast('部分图片超过32MB被跳过'); continue; }
        try {
            var res = await uploadWithThumb(file, false, task);
            if(res && res.url) {
                S_Moments._cmtImgs.push({url:res.url, thumb:res.thumb});
                renderCmtImgs();
                task.done('上传成功');
                toast('上传成功');
            } else { task.fail('上传失败'); toast('上传失败'); }
        } catch(err){ task.fail('上传失败'); toast('上传失败'); }
    }
};
function handleEditVisChange() {
    var v = document.getElementById('edit-vis-select').value;
    document.getElementById('edit-vis-targets').style.display = (v === 'partial_allow' || v === 'partial_deny') ? 'block' : 'none';
}
document.getElementById('edit-vis-select').addEventListener('change', handleEditVisChange);
document.getElementById('edit-vis-select').addEventListener('input', handleEditVisChange);

document.getElementById('cmt-cancel').onclick=function(){closeOv('cmt-ov');};
document.getElementById('cmt-save').onclick=async function(){
  var txt = document.getElementById('cmt-input').value.trim();
  var img = S_Moments._cmtImgs && S_Moments._cmtImgs.length > 0 ? JSON.stringify(S_Moments._cmtImgs) : '';
  if(!txt && !img){ toast('评论或图片不能同时为空'); return; }
  var btn = document.getElementById('cmt-save');
  btn.disabled = true; btn.textContent = '发送中...';
  var d = await call('/api/moments/'+S_Moments._cmtMid+'/comment', 'POST', {content: txt, image: img});
  btn.disabled = false;
  btn.textContent = '发 送';
  if(d.error){
    toast(d.error);
    return;
  }
  closeOv('cmt-ov');
  loadMoments();
  if(document.getElementById('user-moments-ov').classList.contains('on'))loadUserMoments(false);
  if(document.getElementById('pinned-moments-ov').classList.contains('on'))loadPinnedMoments();
};


/* 事件委托：列表与消息区点击 */
document.getElementById('clist').addEventListener('click',function(e){
    var lm=e.target.closest('#load-more-chats');
    if(lm){S.chatsShown=(S.chatsShown||SHOW_N.chats)+SHOW_N.step;renderChats();return;}
    var ci=e.target.closest('.ci');if(!ci)return;
    onChatClick(ci.dataset.type,parseInt(ci.dataset.id,10));
});
function closeAllFriMenus(){
  document.querySelectorAll('.fri-menu.on').forEach(function(m){m.classList.remove('on');});
}
/* 从通讯录直接查看好友朋友圈（不经过资料卡，直接进主页） */
window.viewFriendMoments=function(fid){
  var f=S.friends.find(function(x){return x.id===fid;});
  if(!f){toast('找不到该好友');return;}
  S.pcUser=f;
  openUserMoments();
};
document.getElementById('fri-list').addEventListener('click',function(e){
    var lm=e.target.closest('#load-more-friends');
    if(lm){S.friendsShown=(S.friendsShown||SHOW_N.friends)+SHOW_N.step;renderFriends();return;}
    var chat=e.target.closest('[data-chat]');
  if(chat){closeAllFriMenus();onChatClick('private',parseInt(chat.dataset.chat,10));return;}
  var rm=e.target.closest('[data-remark]');
  if(rm){closeAllFriMenus();openFriendRemark(parseInt(rm.dataset.remark,10));return;}
  var mo=e.target.closest('[data-moments]');
  if(mo){closeAllFriMenus();viewFriendMoments(parseInt(mo.dataset.moments,10));return;}
  var del=e.target.closest('[data-del]');
  if(del){closeAllFriMenus();deleteFriend(parseInt(del.dataset.del,10));return;}
  var blk=e.target.closest('[data-block]');
  if(blk){closeAllFriMenus();blockFriend(parseInt(blk.dataset.block,10));return;}
  var more=e.target.closest('[data-more]');
  if(more){
    var menu=document.getElementById('fri-menu-'+more.dataset.more);
    var wasOpen=menu.classList.contains('on');
    closeAllFriMenus();
    if(!wasOpen)menu.classList.add('on');
    return;
  }
  if(e.target.closest('.fri-menu')){closeAllFriMenus();return;}
  closeAllFriMenus();
  var info=e.target.closest('[data-uid]');
  if(info){showProfile(parseInt(info.dataset.uid,10));}
});
/* 点击列表以外的区域时，自动收起所有展开的菜单 */
document.addEventListener('click',function(e){
  if(!e.target.closest('#fri-list'))closeAllFriMenus();
});/* 已拉黑列表：解除拉黑（面板不存在时跳过，不再中断后续绑定） */
(function(){
  var bl=document.getElementById('blocked-list');
  if(!bl)return;
  bl.addEventListener('click',function(e){
    var b=e.target.closest('[data-unblock]');
    if(b)unblockFriend(parseInt(b.dataset.unblock,10));
  });
})();
document.getElementById('req-list').addEventListener('click',function(e){
  var a=e.target.closest('[data-acc]');if(a){respondReq(parseInt(a.dataset.acc,10),'accept');return;}
  var r=e.target.closest('[data-rej]');if(r){respondReq(parseInt(r.dataset.rej,10),'reject');return;}
  var u=e.target.closest('[data-uid]');if(u){showProfile(parseInt(u.dataset.uid,10));}
});
document.getElementById('ginvite-list').addEventListener('click',function(e){
  var a=e.target.closest('[data-ginv-acc]');if(a){respondGInvite(parseInt(a.dataset.ginvAcc,10),'accept');return;}
  var r=e.target.closest('[data-ginv-rej]');if(r){respondGInvite(parseInt(r.dataset.ginvRej,10),'reject');}
});
document.getElementById('cmsgs').addEventListener('click',function(e){
  var lm=e.target.closest('#load-more');
  if(lm){S.pg++;loadMsgs(false);return;}
      var cpb=e.target.closest('[data-copy]');
      if(cpb){
        var cw=cpb.closest('.mwrap');
        if(cw)cw.classList.remove('show-acts');
        copyMsg(parseInt(cpb.dataset.copy,10));
        return;
      }
      var qb=e.target.closest('[data-quote]');if(qb){var qm=S.msgs.find(function(x){return x.id===parseInt(qb.dataset.quote,10);});if(qm)setQuote(qm);return;}
      var ed=e.target.closest('[data-edit]');if(ed){editMsg(parseInt(ed.dataset.edit,10));return;}
      var rc=e.target.closest('[data-recall]');if(rc){recallMsg(parseInt(rc.dataset.recall,10));return;}
      var img=e.target.closest('.msg-img');
      if(img){
        var wrap=img.closest('.mwrap');
        var mid=(wrap&&wrap.classList.contains('s'))?parseInt(wrap.dataset.mid,10):0;
        var origSrc = img.dataset.raw ? apiUrl('/api/proxy/image?url='+encodeURIComponent(img.dataset.raw)) : img.src;
        openImgView(origSrc,mid,img.dataset.thumb||'');
        return;
      }
  var bubble=e.target.closest('.mwrap .mb');
  if(bubble){
    var w=bubble.closest('.mwrap');
    document.querySelectorAll('.mwrap.show-acts').forEach(function(x){if(x!==w)x.classList.remove('show-acts');});
    w.classList.toggle('show-acts');
  }
});
document.getElementById('ginv-list').addEventListener('click',function(e){
  var b=e.target.closest('[data-invite]');if(b)inviteFriend(parseInt(b.dataset.invite,10));
});
document.getElementById('gpend-list').addEventListener('click',function(e){
  var a=e.target.closest('[data-approve]');if(a){approveMember(parseInt(a.dataset.approve,10),'accept');return;}
  var r=e.target.closest('[data-reject]');if(r){approveMember(parseInt(r.dataset.reject,10),'reject');}
});
document.getElementById('gi-members').addEventListener('click',function(e){
  var role=e.target.closest('[data-role-uid]');
  if(role){setRole(parseInt(role.dataset.roleUid,10),role.dataset.role);return;}
  var kick=e.target.closest('[data-kick]');
  if(kick){kickMember(parseInt(kick.dataset.kick,10));return;}
  var u=e.target.closest('[data-uid]');
  if(u){showProfile(parseInt(u.dataset.uid,10));}
});

/* ====== Web Push 离线通知逻辑 ====== */
var VAPID_PUBLIC_KEY = (window.__SITE_CONFIG__ && window.__SITE_CONFIG__.vapid_public_key) || '';
function urlBase64ToUint8Array(base64String) {
  var padding = '='.repeat((4 - base64String.length % 4) % 4);
  var base64 = (base64String + padding).replace(/\-/g, '+').replace(/_/g, '/');
  var rawData = window.atob(base64);
  var outputArray = new Uint8Array(rawData.length);
  for (var i = 0; i < rawData.length; ++i) { outputArray[i] = rawData.charCodeAt(i); }
  return outputArray;
}
function checkPushStatus() {
  if (!VAPID_PUBLIC_KEY || !('serviceWorker' in navigator) || !('PushManager' in window)) return;
  if (Notification.permission === 'granted') {
    document.getElementById('push-notice-box').style.display = 'none';
    subscribePush();
  } else if (Notification.permission === 'denied') {
    document.getElementById('push-notice-box').style.display = 'none';
  } else {
    document.getElementById('push-notice-box').style.display = 'flex';
  }
}
document.getElementById('push-notice-btn').onclick = function() {
  var ua = navigator.userAgent.toLowerCase();
  var isIOS = /iphone|ipad|ipod/.test(ua);
  var isSA = window.matchMedia('(display-mode:standalone)').matches || window.navigator.standalone;

  if (isIOS && !isSA) {
    document.getElementById('push-ios-guide').style.display = 'block';
    document.getElementById('push-other-guide').style.display = 'none';
    document.getElementById('push-enable-btn').style.display = 'none';
  } else {
    document.getElementById('push-ios-guide').style.display = 'none';
    document.getElementById('push-other-guide').style.display = 'block';
    document.getElementById('push-enable-btn').style.display = 'block';
  }
  openOv('push-guide-ov');
};
document.getElementById('push-enable-btn').onclick = async function() {
  try {
    var permission = await Notification.requestPermission();
    if (permission === 'granted') {
      closeOv('push-guide-ov');
      document.getElementById('push-notice-box').style.display = 'none';
      subscribePush();
      toast('通知已开启');
    } else {
      toast('您拒绝了通知权限');
    }
  } catch (error) { toast('请求通知权限失败'); }
};
async function subscribePush() {
  if (!VAPID_PUBLIC_KEY || !('serviceWorker' in navigator)) return;
  try {
    var reg = await navigator.serviceWorker.register('/sw.js');
    var sub = await reg.pushManager.subscribe({
      userVisibleOnly: true,
      applicationServerKey: urlBase64ToUint8Array(VAPID_PUBLIC_KEY)
    });
    await call('/api/push/subscribe', 'POST', sub);
  } catch (err) { console.error('Push failed:', err); }
}

/* 点击大图遮罩关闭；点击图片或撤回按钮不关闭；关闭时中止原图加载并释放内存 */
document.getElementById('imgview-ov').onclick=function(e){if(e.target===this){ivReset();closeOv('imgview-ov');}};
/* 「查看原图」&「保存图片」按钮 */
(function(){
  var ob=document.getElementById('imgview-orig');
  if(ob)ob.onclick=function(e){e.stopPropagation();ivLoadOriginal();};
  var sb=document.getElementById('imgview-save');
  if(sb)sb.onclick=function(e){e.stopPropagation();ivSaveImage();};
})();
/* ===== 发图方式选择弹窗（预览 + 压缩图 / 原图，支持多图）：弹窗不存在时动态创建 ===== */
(function(){
  if(document.getElementById('img-choice-ov'))return;
  var ov=document.createElement('div');
  ov.className='ov';ov.id='img-choice-ov';
  ov.innerHTML='<div class="modal"><h3 id="ic-title">🖼️ 发送图片</h3>'+
    '<div class="ic-preview" id="ic-preview"></div>'+
    '<div class="hint" style="line-height:1.6">压缩图：自动压缩到 1MB 以内，发送更快、更省流量（推荐）。<br>原图：保留最高画质，大图较慢。</div>'+
    '<div class="ic-actions">'+
      '<div class="ic-row">'+
        '<button class="bsave" id="ic-fast" type="button">⚡ 压缩图发送（推荐）</button>'+
        '<button class="bcancel" id="ic-raw" type="button">📁 原图发送</button>'+
      '</div>'+
      '<button class="ic-cancel" id="ic-cancel" type="button">取消</button>'+
    '</div></div>';
  document.body.appendChild(ov);
  var pv=document.getElementById('ic-preview');
  if(pv)pv.onclick=function(e){
    var del=e.target&&e.target.closest?e.target.closest('[data-ic-del]'):null;
    if(!del)return;
    var idx=parseInt(del.getAttribute('data-ic-del'),10);
    if(!isNaN(idx)&&Array.isArray(S._pendingImgFiles)){
      S._pendingImgFiles.splice(idx,1);
      icRenderChoice();
    }
  };
  document.getElementById('ic-fast').onclick=function(){
    var files=(S._pendingImgFiles||[]).slice();
    icCloseModal();
    if(files.length)doSendImgs(files,false);
  };
  document.getElementById('ic-raw').onclick=function(){
    var files=(S._pendingImgFiles||[]).slice();
    icCloseModal();
    if(files.length)doSendImgs(files,true);
  };
  document.getElementById('ic-cancel').onclick=icCloseModal;
  ov.onclick=function(e){if(e.target===this)icCloseModal();};
  document.addEventListener('keydown',function(e){
    if(e.key==='Escape'&&ov.classList.contains('on'))icCloseModal();
  });
})();
document.getElementById('imgview-recall').onclick=function(e){
  e.stopPropagation();
  var mid=parseInt(this.dataset.mid||'0',10);
  if(mid){recallMsg(mid);closeOv('imgview-ov');}
};

/* 页面隐藏时不主动断流，靠浏览器节流；恢复可见时刷新一次 */
document.addEventListener('visibilitychange',function(){
  if(!document.hidden&&S.token){loadChats();loadReqs();loadGInvites();}
});
/* ============================================================
   设置页（通知 / 修改密码 / 关于）
   ============================================================ */
function openSettings(){
  var descEl = document.getElementById('settings-push-desc');
  if('Notification' in window){
    if(Notification.permission === 'granted') descEl.textContent = '已开启，点击检查订阅状态';
    else if(Notification.permission === 'denied') descEl.textContent = '已被拒绝，点击重新授权';
    else descEl.textContent = '未开启，点击开启';
  }
  openOv('settings-ov');
}
function openPushSettings(){
  closeOv('settings-ov');
  setTimeout(function(){
    openOv('push-settings-ov');
    renderPushStatus();
    loadPushGuide();
  }, 80);
}
function openChangePwd(){
  closeOv('settings-ov');
  setTimeout(function(){
    document.getElementById('pwd-old').value = '';
    document.getElementById('pwd-new').value = '';
    document.getElementById('pwd-confirm').value = '';
    document.getElementById('pwd-err').classList.remove('on');
    openOv('change-pwd-ov');
  }, 80);
}
function openAbout(){
  closeOv('settings-ov');
  setTimeout(function(){ openOv('about-ov'); }, 80);
}
async function doChangePwd(){
  var oldPwd = document.getElementById('pwd-old').value;
  var newPwd = document.getElementById('pwd-new').value;
  var confirmPwd = document.getElementById('pwd-confirm').value;
  var errEl = document.getElementById('pwd-err');
  if(!oldPwd){ showErr(errEl, '请输入当前密码'); return; }
  if(newPwd.length < 6){ showErr(errEl, '新密码至少 6 位'); return; }
  if(newPwd !== confirmPwd){ showErr(errEl, '两次输入的新密码不一致'); return; }
  if(oldPwd === newPwd){ showErr(errEl, '新密码不能与当前密码相同'); return; }
  var btn = document.getElementById('pwd-save');
  btn.disabled = true; btn.textContent = '保存中…';
  var d = await call('/api/me/password', 'PUT', { old_password: oldPwd, new_password: newPwd });
  btn.disabled = false; btn.textContent = '保存';
  if(d.error){ showErr(errEl, d.error); return; }
  closeOv('change-pwd-ov');
  toast('密码已修改，请牢记新密码');
}
function renderPushStatus(){
  var dot = document.getElementById('push-status-dot');
  var title = document.getElementById('push-status-title');
  var desc = document.getElementById('push-status-desc');
  if(!('Notification' in window)){
    dot.style.background = '#9CA3AF';
    title.textContent = '此浏览器不支持通知';
    desc.textContent = '请更换浏览器或使用 PWA';
    return;
  }
  var p = Notification.permission;
  if(p === 'granted'){
    dot.style.background = '#07C160';
    title.textContent = '通知已开启';
    desc.textContent = '当前浏览器已授权，可接收离线推送';
    navigator.serviceWorker.getRegistration().then(function(reg){
      if(!reg) return;
      reg.pushManager.getSubscription().then(function(sub){
        if(!sub) desc.textContent = '权限已授权，但订阅未建立，请点下方重新授权';
      });
    });
  } else if(p === 'denied'){
    dot.style.background = '#E53935';
    title.textContent = '通知已被阻止';
    desc.textContent = '你之前拒绝了通知权限，需重新授权';
  } else {
    dot.style.background = '#F59E0B';
    title.textContent = '通知未开启';
    desc.textContent = '点击下方按钮开启通知权限';
  }
}
async function loadPushGuide(){
  var box = document.getElementById('push-guide-list');
  if(box.dataset.loaded) return;
  box.innerHTML = '<div class="ldots"><span></span><span></span><span></span></div>';
  try{
    var r = await fetch('/push_guide.php?_=' + Date.now());
    var data = await r.json();
    if(data.error){ box.innerHTML = '<div style="padding:16px;color:#D32F2F;font-size:13px">加载失败</div>'; return; }
    box.dataset.loaded = '1';
    box.innerHTML = data.map(function(item){
      var badge = item.recommend ? ' <span style="font-size:10px;background:#07C160;color:#fff;padding:1px 7px;border-radius:99px;margin-left:6px">推荐</span>' : '';
      return '<details style="border-bottom:1px solid var(--border)">' +
        '<summary style="padding:13px 18px;cursor:pointer;font-size:14px;font-weight:700;color:var(--txt);list-style:none">' +
          esc(item.title) + badge +
        '</summary>' +
        '<div style="padding:0 18px 16px;font-size:13px;line-height:1.75;color:var(--txt);white-space:pre-wrap">' +
          esc(item.content) +
        '</div></details>';
    }).join('');
  }catch(e){
    box.innerHTML = '<div style="padding:16px;color:#D32F2F;font-size:13px">加载失败</div>';
  }
}
document.getElementById('settings-entry').onclick = openSettings;
document.getElementById('settings-push-btn').onclick = openPushSettings;
document.getElementById('settings-pwd-btn').onclick = openChangePwd;
document.getElementById('settings-about-btn').onclick = openAbout;

/* ============================================================
   iOS「添加到主屏幕」(PWA) 底部黑条修复 + 诊断面板
   现象：iPhone 主屏幕打开时，页面比屏幕矮一截（实测矮约 59pt），底部露出页面底色 #0E1117，底栏也悬在黑条上面。
   原因：从主屏幕打开时，iOS 给出的「布局视口」(innerHeight / 100dvh / html{height:100%}) 比真实窗口矮，
         CSS 只能在布局视口里排版；超出的那一截只会被页面底色填满，壁纸图也只铺到布局视口。
   做法：只有在「从主屏幕打开 + 竖屏 + 窗口明显比布局视口高 8–120px」这种症状出现时才介入，
         把页面、壁纸和底栏撑到真实窗口高度（100lvh 或 screen.height）；其他任何情况都不改动，
         所以桌面端 / 安卓 / Safari 浏览器里完全不受影响。
   诊断：设置 → 界面风格 → 底部「屏幕 / 全屏诊断信息」；或在页面顶部 150px 内（标题栏附近，不是状态栏）2 秒内连点 5 次；
         或网址带 ?pwadebug=1，都会弹出一个数据面板（可截图）。注意：iOS 状态栏那一条的触摸不会传给网页，所以点那里没反应。
   ============================================================ */
function lqViewH(){
  var v=parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--app-h'));
  return v>0?v:window.innerHeight;
}
var PWAFit=(function(){
  var KEY='ilyk_pwafit_off', root=document.documentElement, t1=0, t2=0, taps=[];
  function standalone(){return root.classList.contains('standalone');}
  function off(){try{return localStorage.getItem(KEY)==='1';}catch(e){return false;}}
  function probe(css){
    var d=document.createElement('div');d.style.cssText='position:fixed;left:0;top:0;width:1px;visibility:hidden;pointer-events:none;'+css;
    document.body.appendChild(d);var r=d.getBoundingClientRect(),cs=getComputedStyle(d),o={h:r.height,pb:parseFloat(cs.paddingBottom)||0,pt:parseFloat(cs.paddingTop)||0};
    document.body.removeChild(d);return o;
  }
  /* 锁定（latch）：本次启动只要观察到过「窗口比布局视口高」的症状，就一直按真实屏幕高度排版，
     不再因为 iOS 的 innerHeight 在 793 ↔ 852 之间来回变化而反复开关（那样会在两种布局之间闪）。
     窗口与屏幕差距过大（键盘 / 分屏 / 横屏）时才解除。 */
  var latched=false;
  function fit(){
    if(!document.body)return;
    var prev=root.style.getPropertyValue('--app-h');
    function clear(){root.classList.remove('pwa-fit');root.style.removeProperty('--app-h');}
    if(!standalone()||off()){latched=false;clear();if(prev&&window.BGB)BGB.sync();return;}
    var inner=window.innerHeight,portrait=window.innerHeight>=window.innerWidth;
    var scr=portrait?Math.max(screen.width,screen.height):Math.min(screen.width,screen.height);
    var lv=probe('height:100lvh').h||0,target=Math.max(inner,lv);
    if(portrait&&scr>target&&scr-target>=8&&scr-target<=120)target=scr;      /* 窗口比布局视口高出一小截：撑到屏幕高度 */
    if(!portrait)latched=false;
    else if(target-inner>=8)latched=true;                                   /* 观察到症状：锁定 */
    if(latched&&portrait&&scr-inner<=120&&inner-scr<=8){
      root.style.setProperty('--app-h',Math.max(scr,target)+'px');root.classList.add('pwa-fit');
    }else{latched=false;clear();}
    if(root.style.getPropertyValue('--app-h')!==prev){if(window.BGB)BGB.sync();if(window.LQ)LQ.kick(500);}
  }
  function schedule(){fit();clearTimeout(t1);clearTimeout(t2);t1=setTimeout(fit,350);t2=setTimeout(fit,1500);}   /* iOS 的视口常常稍后才稳定 */

  function metrics(){
    var g=function(s){var e=document.querySelector(s);if(!e)return '-';var r=e.getBoundingClientRect();return Math.round(r.top)+'→'+Math.round(r.bottom)+' (h'+Math.round(r.height)+')';};
    var sa=probe('padding-bottom:env(safe-area-inset-bottom);padding-top:env(safe-area-inset-top)');
    var vv=window.visualViewport;
    return [
      '主屏幕模式 navigator.standalone='+window.navigator.standalone+'  display-mode:standalone='+(window.matchMedia&&matchMedia('(display-mode: standalone)').matches),
      'html 类：'+root.className,
      'innerWidth×Height：'+innerWidth+' × '+innerHeight,
      'outerHeight：'+outerHeight+'   screen：'+screen.width+' × '+screen.height,
      'visualViewport：'+(vv?(Math.round(vv.width)+' × '+Math.round(vv.height)+' 偏移'+Math.round(vv.offsetTop)+' 缩放'+vv.scale):'无'),
      'documentElement.clientHeight：'+root.clientHeight,
      '100vh / 100dvh / 100svh / 100lvh：'+[probe('height:100vh').h,probe('height:100dvh').h,probe('height:100svh').h,probe('height:100lvh').h].map(Math.round).join(' / '),
      '安全区 上 / 下：'+Math.round(sa.pt)+' / '+Math.round(sa.pb),
      '--app-h：'+(root.style.getPropertyValue('--app-h')||'(未启用修正)'),
      'html / body / #app：'+g('html')+'  |  '+g('body')+'  |  '+g('#app'),
      '底栏 .mob-nav：'+g('.mob-nav'),
      '修正开关：'+(off()?'已关闭':'开启')
    ];
  }
  function showPanel(){
    var p=document.getElementById('pwa-dbg');if(p){p.parentNode.removeChild(p);return;}
    p=document.createElement('div');p.id='pwa-dbg';
    p.style.cssText='position:fixed;left:6px;right:6px;top:56px;z-index:2147483647;background:rgba(0,0,0,.88);color:#8f8;font:11px/1.55 ui-monospace,Menlo,monospace;padding:8px 10px;border-radius:10px;white-space:pre-wrap;word-break:break-all;-webkit-user-select:text;user-select:text';
    var pre=document.createElement('div');p.appendChild(pre);
    function btn(label,fn){var b=document.createElement('button');b.textContent=label;b.style.cssText='margin:6px 6px 0 0;padding:4px 10px;border-radius:8px;border:1px solid #8f8;background:transparent;color:#8f8;font-size:12px';b.onclick=fn;p.appendChild(b);}
    function refresh(){pre.textContent=metrics().join('\n');}
    btn('刷新',function(){fit();refresh();});
    btn(off()?'开启修正':'关闭修正',function(){try{localStorage.setItem(KEY,off()?'0':'1');}catch(e){}fit();p.parentNode.removeChild(p);});
    btn('关闭面板',function(){p.parentNode.removeChild(p);});
    refresh();document.body.appendChild(p);
  }
  function init(){
    schedule();
    window.addEventListener('resize',schedule);window.addEventListener('orientationchange',schedule);
    window.addEventListener('pageshow',schedule);
    document.addEventListener('visibilitychange',function(){if(!document.hidden)schedule();});
    document.addEventListener('touchstart',function(e){
      var t=e.touches&&e.touches[0];if(!t||t.clientY>150)return;
      var n=Date.now();taps=taps.filter(function(x){return n-x<2000;});taps.push(n);
      if(taps.length>=5){taps=[];showPanel();}
    },{passive:true});
    if(/[?&]pwadebug=1/.test(location.search))setTimeout(showPanel,600);
  }
  init();
  return {fit:fit,panel:showPanel,metrics:metrics};
})();

/* ============================================================
   页面背景「预烘焙」（新潮 / 液态玻璃共用，仅手机端）
   新潮模式里，消息 / 通讯录 / 朋友圈 / 我的 的整屏容器每一帧都在对背景做 blur+saturate 的 backdrop-filter，
   而背景是一张静态图，模糊结果每一帧都一样。这里在启动时把「模糊 + 饱和」一次性算好当作页面背景，
   容器就不必再每帧重算（外观几乎一致，滚动更顺、更省电）。
   背景图要读像素就必须带 CORS 头：先直连 bing.php（跳到必应 CDN，不经服务器），被拦截再按需走 bing.php?proxy=1。读不到就什么都不做，保持原样。
   ============================================================ */
var BGB=(function(){
  /* 四个主标签页共用同一份预烘焙模糊壁纸（blur 22 / sat 1.7）：切页或快速拖动气泡时不再更换 body 背景图与 WebGL 背景纹理，彻底杜绝闪黑与整页重绘 */
  var VARIANTS={chats:[22,1.7],contacts:[22,1.7],moments:[22,1.7],me:[22,1.7]};
  var mq=window.matchMedia?matchMedia('(max-width:768px)'):{matches:true};
  var on=false,img=null,loading=false,failed=false,bakes={},urls={},decoded={},cbs=[],lst=[],rt=0,warmT=0;
  var baseCache={dim:'',w:0,h:0,data:null},lastBgUrl='',lastRawUrl='';
  function mk(w,h){var c=document.createElement('canvas');c.width=w;c.height=h;return c;}
  /* 取图路径（按顺序尝试，前一个失败才试下一个）：
       direct = bing.php            → 302 跳到必应 CDN，图片字节由访客浏览器直接向必应下载（不经过你的服务器；必应最终地址带 CORS 头）
       mirror = bing.1949-10-01.top → 你自建的镜像，直接输出图片、无跨域限制
       proxy  = bing.php?proxy=1    → 服务器取图再同源输出的反向代理，最后的保底；只有「确实需要像素」的液态玻璃才允许
     任何一个失败（跨域被拦、404、超时……）都只会触发加载失败，处理方式相同。失败的路径记 3 天，期间不再白白下载。 */
  var KEY_BLOCK='ilyk_bgb_blocked', BLOCK_MS=3*86400000;
  var allowProxy=false, srcKind='', triedProxy=false;
  var SOURCES=[
    {id:'direct',url:function(){return window.BGB_DIRECT_URL||rel('bing.php');}},
    {id:'proxy', url:function(){return window.BGB_PROXY_URL||window.LQ_BG_URL||rel('bing.php?proxy=1');},proxy:true}
  ];
  if(window.__SITE_CONFIG__&&window.__SITE_CONFIG__.bing_enabled===false){SOURCES=[];}
  function rel(p){try{return new URL(p,location.href).href;}catch(e){return p;}}
  function blockedMap(){try{return JSON.parse(localStorage.getItem(KEY_BLOCK)||'{}')||{};}catch(e){return {};}}
  function isBlocked(id){var t=blockedMap()[id];return t>0&&Date.now()-t<BLOCK_MS;}
  function setBlocked(id,on){try{var m=blockedMap();if(on)m[id]=Date.now();else delete m[id];localStorage.setItem(KEY_BLOCK,JSON.stringify(m));}catch(e){}}
  function revokeUrl(u){if(u&&u.indexOf('blob:')===0){try{URL.revokeObjectURL(u);}catch(e){}}}
  function purgeBakes(keepDim){
    for(var k in bakes){
      if(!keepDim||k.split('|')[1]!==keepDim){
        revokeUrl(urls[k]);
        delete bakes[k];delete urls[k];delete decoded[k];
      }
    }
    if(!keepDim||baseCache.dim!==keepDim){baseCache={dim:'',w:0,h:0,data:null};}
  }
  /* 预解码生成的背景图并常驻内存，切换 --lq-page-bg 时合成器直接命中缓存，绝不因异步解码闪黑屏 */
  function predecode(key,u,cb){
    if(!u)return;
    var cur=decoded[key];
    if(cur&&cur.url===u){
      if(cur.ready){if(cb)cb();}
      else if(cb){cur.cbs.push(cb);}
      return;
    }
    var im=new Image();
    var entry={url:u,im:im,ready:false,cbs:cb?[cb]:[]};
    decoded[key]=entry;
    function done(){
      if(entry.ready)return;
      entry.ready=true;
      var f=entry.cbs.splice(0);
      f.forEach(function(fn){fn();});
    }
    im.onload=function(){
      if(im.decode){im.decode().then(done,done);}
      else done();
    };
    im.onerror=done;
    im.src=u;
  }
  function boxes(sigma,n){
    var wi=Math.sqrt(12*sigma*sigma/n+1),wl=Math.floor(wi);if(wl%2===0)wl--;var wu=wl+2;
    var mi=(12*sigma*sigma-n*wl*wl-4*n*wl-3*n)/(-4*wl-4),m=Math.round(mi),r=[];
    for(var i=0;i<n;i++)r.push((i<m?wl:wu-0)/2|0);return r;
  }
  function boxPass(src,dst,w,h,r,horiz){
    var len=horiz?w:h,lines=horiz?h:w,st=horiz?1:w,ls=horiz?w:1,d=1/(r+r+1);
    for(var l=0;l<lines;l++){
      var base=l*ls*4;
      for(var ch=0;ch<3;ch++){
        var o=base+ch,first=src[o],last=src[o+(len-1)*st*4],acc=(r+1)*first;
        for(var j=0;j<r;j++)acc+=src[o+Math.min(j,len-1)*st*4];
        for(var i=0;i<len;i++){
          var add=i+r<len?src[o+(i+r)*st*4]:last,sub=i-r-1>=0?src[o+(i-r-1)*st*4]:first;
          acc+=add-(i-r-1>=0?sub:first);
          dst[o+i*st*4]=acc*d;
        }
      }
    }
  }
  /* 缓存同视口尺寸下的降采样基础像素，避免多标签烘焙重复缩放整张原图 */
  function getBasePixels(img,vw,vh){
    var dim=vw+'x'+vh;
    if(baseCache.dim===dim&&baseCache.data)return baseCache;
    var s=4,w=Math.max(8,Math.ceil(vw/s)),h=Math.max(8,Math.ceil(vh/s));
    var iw=img.naturalWidth||img.width,ih=img.naturalHeight||img.height;
    var sc=Math.max(vw/iw,vh/ih),sw=vw/sc,sh=vh/sc,sx=(iw-sw)/2,sy=(ih-sh)/2;   /* background-size:cover; center */
    var cur=img,rx=sx,ry=sy,rw=sw,rh=sh;
    while(rw>w*2||rh>h*2){
      var nw=Math.max(w,Math.ceil(rw/2)),nh=Math.max(h,Math.ceil(rh/2)),c=mk(nw,nh),x=c.getContext('2d');
      x.imageSmoothingQuality='high';x.drawImage(cur,rx,ry,rw,rh,0,0,nw,nh);cur=c;rx=0;ry=0;rw=nw;rh=nh;
    }
    var c0=mk(w,h),x0=c0.getContext('2d');x0.imageSmoothingQuality='high';x0.drawImage(cur,rx,ry,rw,rh,0,0,w,h);
    var raw=x0.getImageData(0,0,w,h).data;
    var f=new Float32Array(raw.length);
    for(var i=0;i<raw.length;i++)f[i]=raw[i];
    baseCache={dim:dim,w:w,h:h,data:f};
    return baseCache;
  }
  function bake(img,vw,vh,sigma,satv){
    var s=4,base=getBasePixels(img,vw,vh),w=base.w,h=base.h;
    var c0=mk(w,h),x0=c0.getContext('2d'),id=x0.createImageData(w,h),a=id.data;
    var b=new Float32Array(base.data),t=new Float32Array(b.length);
    var rs=boxes(sigma/s,3);
    for(var p=0;p<3;p++){boxPass(b,t,w,h,Math.max(1,rs[p]),true);boxPass(t,b,w,h,Math.max(1,rs[p]),false);}
    for(var k=0;k<a.length;k+=4){
      var R=b[k],G=b[k+1],B=b[k+2],l=R*.213+G*.715+B*.072;
      a[k]=Math.max(0,Math.min(255,l+(R-l)*satv));a[k+1]=Math.max(0,Math.min(255,l+(G-l)*satv));a[k+2]=Math.max(0,Math.min(255,l+(B-l)*satv));a[k+3]=255;
    }
    x0.putImageData(id,0,0);
    return c0;
  }
  /* 不模糊的原壁纸（background-size:cover; center），按 CSS 像素 × min(dpr,2) 绘制；聊天输入框玻璃在「聊天页背景模糊」关闭时折射它 */
  function bakeRaw(img,vw,vh){
    var k=Math.min(window.devicePixelRatio||1,2),w=Math.max(8,Math.round(vw*k)),h=Math.max(8,Math.round(vh*k));
    var iw=img.naturalWidth||img.width,ih=img.naturalHeight||img.height;
    var sc=Math.max(vw/iw,vh/ih),sw=vw/sc,sh=vh/sc,sx=(iw-sw)/2,sy=(ih-sh)/2;
    var c=mk(w,h),x=c.getContext('2d');x.imageSmoothingQuality='high';x.drawImage(img,sx,sy,sw,sh,0,0,w,h);
    return c;
  }
  function tabName(){var t=(window.S&&window.S.tab)||'chats';return VARIANTS[t]?t:'chats';}
  /* 相同模糊/饱和参数的标签（如通讯录与朋友圈均为 22/1.7）共享同一份烘焙结果 */
  function variantId(tab){
    if(tab==='raw')return 'raw';
    var v=VARIANTS[tab]||VARIANTS.chats;
    return v[0]+','+v[1];
  }
  function encodeUrlAsync(key,canvas){
    if(urls[key]||!canvas)return;
    if(canvas.toBlob&&typeof URL!=='undefined'&&URL.createObjectURL){
      canvas.toBlob(function(blob){
        if(!blob||bakes[key]!==canvas)return;
        if(urls[key])return;
        urls[key]=URL.createObjectURL(blob);
        predecode(key,urls[key]);
      },'image/jpeg',.92);
    }else{
      try{urls[key]=canvas.toDataURL('image/jpeg',.92);predecode(key,urls[key]);}catch(e){}
    }
  }
  function ensure(tab,needSyncUrl){
    if(!img)return '';
    var vw=Math.max(1,innerWidth),vh=Math.max(1,lqViewH()),dim=vw+'x'+vh,key=variantId(tab)+'|'+dim;
    if(!bakes[key]){
      purgeBakes(dim);   /* 尺寸变了：丢掉旧的并释放 blob URL */
      if(tab==='raw'){bakes[key]=bakeRaw(img,vw,vh);}
      else{
        var v=VARIANTS[tab]||VARIANTS.chats;
        bakes[key]=bake(img,vw,vh,v[0],v[1]);
        if(needSyncUrl){
          try{urls[key]=bakes[key].toDataURL('image/jpeg',.92);predecode(key,urls[key]);}catch(e){}
        }else{
          encodeUrlAsync(key,bakes[key]);
        }
      }
    }else if(needSyncUrl&&tab!=='raw'&&!urls[key]){
      try{urls[key]=bakes[key].toDataURL('image/jpeg',.92);predecode(key,urls[key]);}catch(e){}
    }
    return key;
  }
  /* 空闲时提前把其余标签页（通讯录/朋友圈、我的）的模糊背景烘焙好并预解码，切页瞬间 0ms 阻塞且不闪屏 */
  function scheduleWarmUp(){
    clearTimeout(warmT);
    if(!on||!img||!mq.matches)return;
    var queue=['chats','contacts','me'];
    var idx=0;
    function step(){
      warmT=0;
      if(!on||!img||!mq.matches||idx>=queue.length)return;
      ensure(queue[idx++],false);
      if(idx<queue.length){
        if(window.requestIdleCallback)warmT=setTimeout(function(){requestIdleCallback(step,{timeout:300});},60);
        else warmT=setTimeout(step,90);
      }
    }
    warmT=setTimeout(function(){
      if(window.requestIdleCallback)requestIdleCallback(step,{timeout:400});
      else step();
    },180);
  }
  function applyBgUrl(h,u){
    if(u===lastBgUrl)return;
    if(lastBgUrl)h.style.setProperty('--lq-page-bg-prev','url("'+lastBgUrl+'")');
    lastBgUrl=u;
    h.style.setProperty('--lq-page-bg','url("'+u+'")');
  }
  /* 把当前页面对应的烘焙图设成页面背景，并打上 bg-baked 类（CSS 据此关掉容器的 backdrop-filter） */
  function publish(){
    var h=document.documentElement;
    if(!on||!img||!mq.matches){
      if(h.classList.contains('bg-baked'))h.classList.remove('bg-baked');
      if(lastBgUrl){h.style.removeProperty('--lq-page-bg');h.style.removeProperty('--lq-page-bg-prev');lastBgUrl='';}
      if(lastRawUrl){h.style.removeProperty('--lq-page-raw');lastRawUrl='';}
      return;
    }
    var key=ensure(tabName(),true);
    var u=urls[key];
    if(!u){
      if(h.classList.contains('bg-baked'))h.classList.remove('bg-baked');
      return;
    }
    var dec=decoded[key];
    if(!lastBgUrl||(dec&&dec.url===u&&dec.ready)){
      applyBgUrl(h,u);
    }else{
      /* 新标签背景尚未完成解码：先保持当前已解码背景显示，解码完成瞬间无缝切换，彻底杜绝闪黑 */
      predecode(key,u,function(){
        if(!on||!img||!mq.matches)return;
        if(ensure(tabName(),false)===key&&urls[key]===u)applyBgUrl(h,u);
      });
    }
    if(!h.classList.contains('bg-baked'))h.classList.add('bg-baked');
    /* 聊天页要显示和新潮一样清晰的原壁纸：把成功读取的那个地址也交给 CSS（浏览器缓存里已有，不会重复下载） */
    try{
      var raw=String(img.src).replace(/"/g,'%22');
      if(raw!==lastRawUrl){lastRawUrl=raw;h.style.setProperty('--lq-page-raw','url("'+raw+'")');}
    }catch(e){}
  }
  function tryLoad(url,done){
    var im=new Image(),finished=false;
    var timer=setTimeout(function(){
      if(finished)return;
      finished=true;
      im.onload=null;im.onerror=null;
      try{im.src='';}catch(e){}
      done(null);
    },6000);
    im.crossOrigin='anonymous';
    im.onload=function(){if(finished)return;finished=true;clearTimeout(timer);done(im);};
    im.onerror=function(){if(finished)return;finished=true;clearTimeout(timer);done(null);};
    im.src=url;
  }
  function settle(ok){loading=false;var f=cbs.splice(0);f.forEach(function(c){c(ok);});}
  function load(){
    if(img||loading||failed)return;
    loading=true;
    var list=SOURCES.filter(function(s){return !isBlocked(s.id)&&(!s.proxy||allowProxy);});
    var skippedProxy=!allowProxy&&!isBlocked('proxy');
    (function next(k){
      if(k>=list.length){
        failed=true;
        console.warn('[BGB] '+(skippedProxy?'直连与镜像都不可用，且当前模式不允许走服务器代理：':'所有取图路径都失败：')+'不做背景预烘焙，保持原样');
        settle(false);return;
      }
      var s=list[k];
      if(s.proxy)triedProxy=true;
      tryLoad(s.url(),function(im){
        if(im){
          img=im;srcKind=s.id;setBlocked(s.id,false);
          console.info('[BGB] 背景图来源：'+({direct:'必应 CDN 直连（不经服务器）',mirror:'自建镜像 bing.1949-10-01.top',proxy:'bing.php?proxy=1 反向代理（经你的服务器）'})[s.id]);
          publish();scheduleWarmUp();settle(true);
        }else{setBlocked(s.id,true);next(k+1);}
      });
    })(0);
  }
  /* wantProxy：调用方确实需要像素（液态玻璃底栏），允许在直连不行时走代理 */
  function whenReady(cb,wantProxy){
    if(wantProxy)allowProxy=true;
    if(img){cb(true);return;}
    if(failed){if(wantProxy&&!triedProxy){failed=false;cbs.push(cb);load();}else cb(false);return;}
    cbs.push(cb);load();
  }
  function enable(opts){
    allowProxy=!!(opts&&opts.proxy);
    if(on){if(failed&&allowProxy&&!triedProxy){failed=false;load();}return;}
    on=true;failed=false;
    if(mq.matches)load();
    var f=function(){clearTimeout(rt);rt=setTimeout(function(){if(mq.matches&&!img)load();publish();scheduleWarmUp();},150);};
    window.addEventListener('resize',f);lst.push(['resize',f]);
    publish();scheduleWarmUp();
  }
  function disable(){
    if(!on)return;on=false;
    lst.forEach(function(l){window.removeEventListener(l[0],l[1]);});lst=[];clearTimeout(rt);clearTimeout(warmT);
    purgeBakes('');
    lastBgUrl='';lastRawUrl='';
    var h=document.documentElement;h.classList.remove('bg-baked');h.style.removeProperty('--lq-page-bg');h.style.removeProperty('--lq-page-bg-prev');h.style.removeProperty('--lq-page-raw');
  }
  return {enable:enable,disable:disable,sync:publish,whenReady:whenReady,
    canvasFor:function(tab){var k=ensure(tab,false);return k?{key:k,canvas:bakes[k],raw:tab==='raw'}:null;},
    get ready(){return !!img;},get failed(){return failed;},get source(){return srcKind;}};
})();

/* ============================================================
   液态玻璃模式（只作用于手机端底部导航「弹丸」）
   思路与演示页一致：把「玻璃后面的东西」画成纹理，由片元着色器按圆角矩形做逐像素折射。
   - 背景：同源代理拿到背景图 → 预先模糊+饱和（等同新潮模式里容器的 backdrop-filter）→ 作为纹理
   - 内容：把弹丸正下方的 DOM（卡片底色/边框/文字/头像/图片）按真实排版画进一张小 2D 画布 → 作为纹理
   - 折射：边缘凸透镜 + RGB 色散 + 高光/内阴影，全部在 GLSL 里实时算
   - 只在「有变化」时才渲染（滚动、切页、新消息、气泡滑动），静止时 GPU 零占用
   任何一步失败（无 WebGL / 背景图读不到 / 着色器编译失败）都会自动退回新潮模式的原有底栏。
   ============================================================ */
var LQ_DEF={str:90,clear:50};    /* 默认对标 qmsdh/Liquid-Glass 渲染模型（折射 90，默认透明度 50% 兼顾可见度） */
var LQ_P={str:LQ_DEF.str,clear:LQ_DEF.clear};      /* 底栏与聊天输入框共用的玻璃参数（折射强度 / 玻璃透明度） */
function syncLqVars(){
  var h=document.documentElement;if(!h)return;
  var clr=Math.max(0,Math.min(1,LQ_P.clear/100)),frost=1-clr,st=h.style;
  st.setProperty('--lq-clear',clr.toFixed(3));
  st.setProperty('--lq-frost',frost.toFixed(3));
  /* 聊天输入框衬底 / 引用条 / 非 WebGL 回退底栏随「玻璃透明度」联动，高透明时保持水感透亮不发白 */
  st.setProperty('--lq-txta-a',(0.12+0.36*frost*frost+0.05*frost).toFixed(3));
  st.setProperty('--lq-txta-fa',(0.28+0.36*frost).toFixed(3));
  st.setProperty('--lq-txta-bd',(0.34+0.28*frost).toFixed(3));
  st.setProperty('--lq-txta-hi',(0.55+0.32*clr).toFixed(3));
  st.setProperty('--lq-quote-a',(0.30+0.46*frost).toFixed(3));
  st.setProperty('--lq-fb-a1',(0.14+0.44*frost).toFixed(3));
  st.setProperty('--lq-fb-a2',(0.04+0.24*frost).toFixed(3));
  st.setProperty('--lq-fb-blur',Math.round(8+22*frost)+'px');
  st.setProperty('--lq-sh-a',(0.14+0.10*frost).toFixed(3));
}
function makeLQ(cfg){
  var M=24;                       /* 画布比弹丸四周多出的边距（css px），给边缘抗锯齿用 */
  var P=LQ_P;         /* 用户可调：折射强度 0–180（默认 90）、玻璃透明度 0–100（默认 50） */
  var KEY_STR='ilyk_lq_str', KEY_CLR='ilyk_lq_clear', KEY_VER='ilyk_lq_ver', LQ_VER='lg_clear_v2', BUB_K=1.26;   /* 选中气泡的折射 = 弹丸 × 1.26 */
  var mq=window.matchMedia?matchMedia('(max-width:768px)'):{matches:true};

  var enabled=false, running=false, failed=false;
  var nav=null, cv=null, gl=null, prog=null, U={}, tI=null, tBg=null;
  var curKey='', curBgBlur=1;
  var itemsC=null, itemsX=null, D=1, CW=0, CH=0, IW=0, IH=0, texW=0, texH=0;
  var dirty=true, contentDirty=true, contentVer=0, raf=0, until=0, ptr=null, rg=null, maxD=2, calib=0, calSum=0;
  var lastRoot=null, lastCrKey='', lastClrK=-1, lastNr=null, cachedBi=null;
  var grBuf=new Float32Array(8), giBuf=new Float32Array(8), calPx=new Uint8Array(4), lastDraw=null;
  var cache={}, gradCache={}, ascCache={}, observers=[], listeners=[], LQ_PROF=!!window.LQ_PROF, prof={n:0,paint:0,draw:0};

  /* ---------------- 工具 ---------------- */
  function mk(w,h){var c=document.createElement('canvas');c.width=w;c.height=h;return c;}
  function on(t,ev,fn,o){t.addEventListener(ev,fn,o);listeners.push([t,ev,fn,o]);}
  function isActive(){return !cfg.active||cfg.active();}

  /* ---------------- 背景：预模糊 + 饱和（JS 实现，所有浏览器一致） ---------------- */
  function applyBake(){
    var c=BGB.canvasFor(cfg.bgTab());
    if(!c)return false;
    curBgBlur=c.raw?0:1;
    if(c.key!==curKey){
      curKey=c.key;
      if(gl&&tBg){gl.activeTexture(gl.TEXTURE2);gl.bindTexture(gl.TEXTURE_2D,tBg);
        gl.pixelStorei(gl.UNPACK_FLIP_Y_WEBGL,false);gl.pixelStorei(gl.UNPACK_PREMULTIPLY_ALPHA_WEBGL,false);
        gl.texImage2D(gl.TEXTURE_2D,0,gl.RGBA,gl.RGBA,gl.UNSIGNED_BYTE,c.canvas);}
      BGB.sync();
    }
    return true;
  }

  /* ---------------- WebGL（保持原弹丸胶囊轮廓，渲染效果对齐 qmsdh/Liquid-Glass 默认 Clear 模式） ---------------- */
  /* 顶点着色器按实际玻璃外接矩形 Q（NDC）绘制，跳过四周透明留白区域，像素渲染结果完全一致 */
  var VS='attribute vec2 a;uniform vec4 Q;void main(){gl_Position=vec4(mix(Q.xy,Q.zw,a*.5+.5),0.,1.);}';
  var FS=[
  '#ifdef GL_FRAGMENT_PRECISION_HIGH','precision highp float;','#else','precision mediump float;','#endif',
  'uniform vec2 R,O,invVP,invR;uniform float D,clr;uniform int N;uniform sampler2D B,P;',
  'uniform vec4 gr[2];uniform vec4 gi[2];',
  /* 保留原弹丸圆角胶囊轮廓（圆弧端头），法线严格连续 */
  'float sdb(vec2 p,vec2 b,float r){vec2 q=abs(p)-b+r;return min(max(q.x,q.y),0.)+length(max(q,0.))-r;}',
  'vec2 sdn(vec2 p,vec2 b,float r){',
  ' vec2 q=abs(p)-b+r;',
  ' return (q.x>0.||q.y>0.)?sign(p)*normalize(max(q,0.)+1e-6):(q.x>q.y?vec2(sign(p.x),0.):vec2(0.,sign(p.y)));}',
  'vec3 sat(vec3 c,float s){return clamp(mix(vec3(dot(c,vec3(.213,.715,.072))),c,s),0.,1.);}',
  /* 斯涅尔（Snell）物理折射位移（IOR = 1.5） */
  'float snell(float slope,float h,float ior){',
  ' float inv=inversesqrt(1.+slope*slope);',
  ' float s1=slope*inv,c1=inv;',
  ' float s2=clamp(s1/ior,-.98,.98),c2=sqrt(max(1.-s2*s2,1e-4));',
  ' float tanD=(s1*c2-c1*s2)/max(c1*c2+s1*s2,1e-4);',
  ' return h*tanD;}',
  /* 场景 = 页面背景 + 玻璃下方 DOM 内容纹理 */
  'vec3 sc(vec2 c){vec3 o=texture2D(P,clamp((c+O)*invVP,0.,1.)).rgb;vec4 t=texture2D(B,clamp(c*invR,0.,1.));return o*(1.-t.a)+t.rgb;}',
  /* 8 点黄金角 Vogel 盘柔化：默认 Clear(uBlur=0) 直接返回单次采样，零模糊、零额外开销 */
  'vec3 blur8(vec2 c,float s){',
  ' if(s<=.15)return sc(c);',
  ' vec3 a=vec3(0.);',
  ' for(int i=0;i<8;i++){float f=float(i)+.5,r=s*sqrt(f/8.),t=f*2.39996;a+=sc(c+r*vec2(cos(t),sin(t)));}',
  ' return a/8.;}',
  'vec3 shade(vec4 rc,vec4 gv,vec2 c,vec2 h,vec2 q,float rd,float sd,float S,float isBub){',
  ' vec2 n=sdn(q,h,rd);',
  ' float bz=max(10.,min(rd*1.05,min(rc.z,rc.w)/2.3));',
  ' float u=clamp(-sd/bz,0.,1.),t1=1.-u,t2=t1*t1,t4=t2*t2;',
  ' float hc=sqrt(sqrt(max(1.-t4,1e-5)));',
  ' float slope=min((t2*t1)/max(hc*hc*hc,.08),5.);',
  /* qmsdh/Liquid-Glass 默认 Clear 模式：超椭圆 Snell 边缘折射（中间零畸变，边缘顺滑弯折） */
  ' float str=S/90.;',
  ' float th=bz*str*.95,baseH=th*.45;',
  ' float sh=snell(slope*.72,baseH+hc*th,1.5);',
  ' vec2 o=-n*sh;',
  /* 透明度滑块对标：clr=1(100%) 时 uBlur=0 完全清澈；拉低透明度平滑过渡到常规/磨砂模糊 */
  ' float frost=1.-clr;',
  ' float uBlur=frost>.02?frost*(3.+4.*frost):0.;',
  ' vec3 col;',
  ' float om=length(o);',
  /* 物理 RGB 色散（uDisp=0.04）：蓝光折射率 > 红光（R 弯折更小，B 弯折更大），仅在边缘折射带出现 */
  ' if(om>.35){',
  '  float br=uBlur*.8;',
  '  col=vec3(blur8(c+o*.96,br).r,blur8(c+o,br).g,blur8(c+o*1.04,br).b);',
  ' }else{',
  '  col=blur8(c+o,uBlur);',
  ' }',
  ' col=sat(col,1.32);',
  /* iOS 26 Clear 质感层：自适应底色亮度 + Fresnel 边缘光泽 + 双侧方向性高光(-135°) + 跟手光斑 */
  ' float lum=dot(col,vec3(.213,.715,.072));',
  ' float fresnel=pow(clamp(1.-u,0.,1.),2.6);',
  ' col=mix(col,vec3(1.),mix(.07,.02,lum)+frost*frost*.30);',
  ' col=mix(col,col*.86,smoothstep(.45,.95,lum)*fresnel*.45);',
  ' vec2 ldir=vec2(-.70710678,-.70710678);',
  ' float ndl=dot(n,ldir);',
  ' float rimLine=exp(-max(-sd,0.)/1.35);',
  ' float rimGlow=exp(-max(-sd,0.)/max(bz*.32,5.));',
  ' float spec1=pow(max(ndl,0.),2.1);',
  ' float spec2=pow(max(-ndl,0.),2.5)*.48;',
  ' float dirRim=(spec1+spec2)*(.68*rimLine+.22*rimGlow)+.14*rimLine;',
  ' vec2 l=q+h;',
  ' float ptr=clamp(1.-length(l-gv.yz)/165.,0.,1.);',
  ' float ptrGlow=ptr*ptr*(.18+.32*fresnel);',
  ' float topSheen=.10*(1.-clamp(length((l-vec2(h.x,0.))/(rc.zw*vec2(1.2,.65)))/.55,0.,1.))*fresnel;',
  ' float bubLift=isBub*.05*(.35+.65*fresnel);',
  ' float addLight=clamp(dirRim+ptrGlow+topSheen+bubLift,0.,.92);',
  ' col=1.-(1.-col)*(1.-vec3(addLight));',
  ' return clamp(col,0.,1.);}',
  'void main(){',
  ' vec2 c=vec2(gl_FragCoord.x,R.y-gl_FragCoord.y)/D;',
  ' vec4 r0=gr[0];vec2 h0=r0.zw*.5,q0=c-r0.xy-h0;float rd0=min(gi[0].x,min(h0.x,h0.y)),sd0=sdb(q0,h0,rd0),cv0=clamp(.5-sd0*D,0.,1.);',
  ' float cv1=0.;vec4 r1;vec2 h1,q1;float rd1=0.,sd1=0.;',
  ' if(N>1){r1=gr[1];h1=r1.zw*.5;q1=c-r1.xy-h1;rd1=min(gi[1].x,min(h1.x,h1.y));sd1=sdb(q1,h1,rd1);cv1=clamp(.5-sd1*D,0.,1.);}',
  ' if(cv0<=0.&&cv1<=0.)discard;',
  ' vec3 col=vec3(0.);float al=0.;',
  /* 气泡完全覆盖的像素直接跳过底层弹丸着色，避免重复采样与计算，渲染结果完全一致 */
  ' if(cv1>=1.){col=shade(r1,gi[1],c,h1,q1,rd1,sd1,gi[1].w,1.);al=1.;}',
  ' else{',
  '  if(cv0>0.){col=shade(r0,gi[0],c,h0,q0,rd0,sd0,gi[0].w,0.);al=cv0;}',
  '  if(cv1>0.){vec3 b=shade(r1,gi[1],c,h1,q1,rd1,sd1,gi[1].w,1.);col=mix(col,b,cv1);al=max(al,cv1);}',
  ' }',
  ' gl_FragColor=vec4(col*al,al);}'
  ].join('\n');

  function compile(t,s){var o=gl.createShader(t);gl.shaderSource(o,s);gl.compileShader(o);
    if(!gl.getShaderParameter(o,gl.COMPILE_STATUS)){console.warn('[LQ] shader:',gl.getShaderInfoLog(o));return null;}return o;}
  function texInit(unit,t){gl.activeTexture(gl.TEXTURE0+unit);gl.bindTexture(gl.TEXTURE_2D,t);
    [[gl.TEXTURE_MIN_FILTER,gl.LINEAR],[gl.TEXTURE_MAG_FILTER,gl.LINEAR],[gl.TEXTURE_WRAP_S,gl.CLAMP_TO_EDGE],[gl.TEXTURE_WRAP_T,gl.CLAMP_TO_EDGE]]
      .forEach(function(p){gl.texParameteri(gl.TEXTURE_2D,p[0],p[1]);});}

  function initGL(){
    cv=document.createElement('canvas');cv.id=cfg.canvasId;cv.setAttribute('aria-hidden','true');
    gl=cv.getContext('webgl',{antialias:false,alpha:true,premultipliedAlpha:true,powerPreference:'default'});
    if(!gl)return false;
    var vs=compile(gl.VERTEX_SHADER,VS),fs=compile(gl.FRAGMENT_SHADER,FS);if(!vs||!fs)return false;
    prog=gl.createProgram();gl.attachShader(prog,vs);gl.attachShader(prog,fs);gl.linkProgram(prog);
    if(!gl.getProgramParameter(prog,gl.LINK_STATUS)){console.warn('[LQ] link:',gl.getProgramInfoLog(prog));return false;}
    gl.useProgram(prog);
    var buf=gl.createBuffer();gl.bindBuffer(gl.ARRAY_BUFFER,buf);
    gl.bufferData(gl.ARRAY_BUFFER,new Float32Array([-1,-1,1,-1,-1,1,-1,1,1,-1,1,1]),gl.STATIC_DRAW);
    var ap=gl.getAttribLocation(prog,'a');gl.enableVertexAttribArray(ap);gl.vertexAttribPointer(ap,2,gl.FLOAT,false,0,0);
    ['Q','R','O','invVP','invR','D','clr','N','B','P','gr[0]','gi[0]'].forEach(function(n){U[n]=gl.getUniformLocation(prog,n);});
    gl.uniform1i(U.B,0);gl.uniform1i(U.P,2);
    tI=gl.createTexture();texInit(0,tI);
    gl.texImage2D(gl.TEXTURE_2D,0,gl.RGBA,1,1,0,gl.RGBA,gl.UNSIGNED_BYTE,new Uint8Array([0,0,0,0]));
    texW=1;texH=1;
    tBg=gl.createTexture();texInit(2,tBg);
    gl.texImage2D(gl.TEXTURE_2D,0,gl.RGBA,1,1,0,gl.RGBA,gl.UNSIGNED_BYTE,new Uint8Array([128,128,128,255]));
    gl.enable(gl.BLEND);gl.blendFunc(gl.ONE,gl.ONE_MINUS_SRC_ALPHA);
    cv.addEventListener('webglcontextlost',function(e){e.preventDefault();fail('context lost');});
    itemsC=mk(8,8);itemsX=itemsC.getContext('2d');rg=document.createRange();
    return true;
  }

  /* ---------------- 把弹丸下方的 DOM 画进内容纹理 ---------------- */
  function alphaOf(c){
    if(!c||c==='transparent'||c==='rgba(0, 0, 0, 0)')return 0;
    var m=c.match(/rgba?\(([^)]*)\)/);if(!m)return 0;
    var p=m[1].split(/[ ,\/]+/).filter(Boolean);return p.length>3?parseFloat(p[3]):1;
  }
  function parseGrad(bgi){
    var g=gradCache[bgi];
    if(g!==undefined)return g;
    var cols=bgi.match(/rgba?\([^)]*\)/g);
    if(!cols||cols.length<2){gradCache[bgi]=null;return null;}
    var am=bgi.match(/(-?\d+(?:\.\d+)?)deg/),ang=(am?parseFloat(am[1]):180)*Math.PI/180;
    g={cols:cols,dx:Math.sin(ang),dy:-Math.cos(ang)};
    gradCache[bgi]=g;return g;
  }
  function getImg(url){
    var e=cache[url];if(e)return e;e=cache[url]={im:new Image(),ok:false,bad:false};
    e.im.crossOrigin='anonymous';
    e.im.onload=function(){e.ok=true;contentDirty=true;dirty=true;schedule();};
    e.im.onerror=function(){e.bad=true;contentDirty=true;dirty=true;schedule();};
    e.im.src=url;return e;}
  function rrect(x,a,b,w,h,r){r=Math.max(0,Math.min(r,w/2,h/2));x.beginPath();x.moveTo(a+r,b);
    x.arcTo(a+w,b,a+w,b+h,r);x.arcTo(a+w,b+h,a,b+h,r);x.arcTo(a,b+h,a,b,r);x.arcTo(a,b,a+w,b,r);x.closePath();}
  function paintBox(x,el,cs,r,op,st){
    var rad=parseFloat(cs.borderTopLeftRadius)||0,bgi=cs.backgroundImage,drew=false;
    x.globalAlpha=op;
    if(bgi&&bgi!=='none'&&bgi.indexOf('gradient')>-1){
      var gd=parseGrad(bgi);
      if(gd){
        var L=(Math.abs(r.width*gd.dx)+Math.abs(r.height*gd.dy))/2,cx=r.left+r.width/2,cy=r.top+r.height/2,
            g=x.createLinearGradient(cx-gd.dx*L,cy-gd.dy*L,cx+gd.dx*L,cy+gd.dy*L),cols=gd.cols;
        for(var i=0;i<cols.length;i++)g.addColorStop(i/(cols.length-1),cols[i]);
        x.fillStyle=g;st.fill='';
        if(rad>.5){rrect(x,r.left,r.top,r.width,r.height,rad);x.fill();}
        else x.fillRect(r.left,r.top,r.width,r.height);
        drew=true;
      }
    }
    if(!drew){
      var bgc=cs.backgroundColor;
      if(alphaOf(bgc)>.004){
        if(st.fill!==bgc){x.fillStyle=bgc;st.fill=bgc;}
        if(rad>.5){rrect(x,r.left,r.top,r.width,r.height,rad);x.fill();}
        else x.fillRect(r.left,r.top,r.width,r.height);
      }
    }
    if(cs.borderTopStyle!=='none'&&cs.borderTopWidth!=='0px'){
      var bw=parseFloat(cs.borderTopWidth)||0;
      if(bw>0&&alphaOf(cs.borderTopColor)>.004){
        rrect(x,r.left+bw/2,r.top+bw/2,r.width-bw,r.height-bw,Math.max(0,rad-bw/2));x.lineWidth=bw;x.strokeStyle=cs.borderTopColor;x.stroke();}
    }
    if(bgi&&bgi!=='none'&&bgi.indexOf('gradient')<0){
      var bu=bgi.match(/url\(["']?([^"')]+)["']?\)/);
      if(bu){var e=getImg(bu[1]);
        if(e.ok){x.save();rrect(x,r.left,r.top,r.width,r.height,rad);x.clip();
          var iw=e.im.naturalWidth,ih=e.im.naturalHeight,s=Math.max(r.width/iw,r.height/ih);
          try{x.drawImage(e.im,r.left+(r.width-iw*s)/2,r.top+(r.height-ih*s)/2,iw*s,ih*s);}catch(_){}x.restore();st.font='';st.fill='';}
        else{rrect(x,r.left,r.top,r.width,r.height,rad);x.fillStyle='rgba(255,255,255,.35)';st.fill='';x.fill();}}
    }
    if(el.tagName==='IMG'){
      var u=el.currentSrc||el.src;
      if(u){var e2=getImg(u);x.save();rrect(x,r.left,r.top,r.width,r.height,rad);x.clip();
        if(e2.ok){var iw2=e2.im.naturalWidth,ih2=e2.im.naturalHeight,s2=Math.max(r.width/iw2,r.height/ih2);
          try{x.drawImage(e2.im,r.left+(r.width-iw2*s2)/2,r.top+(r.height-ih2*s2)/2,iw2*s2,ih2*s2);}catch(_){}}
        else{x.fillStyle='rgba(255,255,255,.35)';x.fillRect(r.left,r.top,r.width,r.height);}
        x.restore();st.font='';st.fill='';}}
  }
  function charRect(n,s,i,end){
    var j=i+1,cd=s.charCodeAt(i);
    if(cd>=0xD800&&cd<=0xDBFF&&j<end)j++;
    rg.setStart(n,i);rg.setEnd(n,j);
    var rs=rg.getClientRects();
    return rs.length?{r:rs[0],next:j}:null;
  }
  function probeRect(n,s,idx,lo,hi){
    for(var i=idx;i<hi;i++){
      if(/\s/.test(s[i]))continue;
      var p=charRect(n,s,i,hi);
      if(p)return p;
    }
    for(var j=idx-1;j>=lo;j--){
      if(/\s/.test(s[j]))continue;
      var p2=charRect(n,s,j,hi);
      if(p2)return p2;
    }
    return null;
  }
  /* 按行绘制文本（单行 1 次 fillText，多行按可见行二分定位），替代逐字符 Range.getClientRects */
  function paintText(x,n,pcs,pr,band,op,st){
    var s=n.nodeValue;if(!s)return;
    var a=0,b=s.length;
    while(a<b&&/\s/.test(s[a]))a++;
    while(b>a&&/\s/.test(s[b-1]))b--;
    if(a>=b)return;
    rg.setStart(n,a);rg.setEnd(n,b);
    var rb=rg.getBoundingClientRect();
    if(rb.right<band.l||rb.left>band.r||rb.bottom<band.t||rb.top>band.b)return;
    var rects=rg.getClientRects();
    if(!rects.length)return;
    var fontStr=pcs.fontStyle+' '+pcs.fontWeight+' '+pcs.fontSize+' '+pcs.fontFamily;
    if(st.font!==fontStr){x.font=fontStr;st.font=fontStr;}
    var asc=ascCache[fontStr];
    if(asc===undefined){asc=x.measureText('Hg').fontBoundingBoxAscent||parseFloat(pcs.fontSize)*.8;ascCache[fontStr]=asc;}
    x.globalAlpha=op;
    if(st.fill!==pcs.color){x.fillStyle=pcs.color;st.fill=pcs.color;}
    var ws=pcs.whiteSpace,pre=(ws==='pre'||ws==='pre-wrap'||ws==='break-spaces');
    var needClip=(pcs.overflowX==='hidden'||pcs.overflowX==='clip'||pcs.overflow==='hidden'||pcs.overflow==='clip')&&(rb.right>pr.right+1||rb.left<pr.left-1);
    if(needClip){x.save();x.beginPath();x.rect(pr.left,pr.top,pr.width,pr.height);x.clip();}
    if(rects.length===1){
      var r0=rects[0];
      if(r0.right>=band.l&&r0.left<=band.r&&r0.bottom>=band.t&&r0.top<=band.b){
        var seg=s.slice(a,b);
        if(!pre)seg=seg.replace(/\s+/g,' ');
        x.fillText(seg,r0.left,r0.top+asc);
      }
    }else{
      var anyVis=false;
      for(var k=0;k<rects.length;k++){
        var rk=rects[k];
        if(rk.right>=band.l&&rk.left<=band.r&&rk.bottom>=band.t&&rk.top<=band.b){anyVis=true;break;}
      }
      if(anyVis){
        var lo=a,hi=b;
        while(lo<hi){
          var mid=(lo+hi)>>1;
          var prb=probeRect(n,s,mid,lo,hi);
          if(!prb){hi=mid;continue;}
          if(prb.r.bottom<band.t)lo=prb.next;
          else hi=mid;
        }
        var pos=lo;
        while(pos<b){
          while(pos<b&&/\s/.test(s[pos]))pos++;
          if(pos>=b)break;
          var startP=charRect(n,s,pos,b);
          if(!startP){pos++;continue;}
          var rStart=startP.r;
          if(rStart.top>band.b)break;
          var lim=b;
          if(pre){var nl=s.indexOf('\n',pos);if(nl>=0&&nl<lim)lim=nl;}
          var lineTol=Math.max(4,rStart.height*.6),llo=startP.next,lhi=lim;
          while(llo<lhi){
            var lmid=(llo+lhi)>>1;
            var lp=probeRect(n,s,lmid,llo,lhi);
            if(!lp){lhi=lmid;continue;}
            if(Math.abs(lp.r.top-rStart.top)<lineTol)llo=lp.next;
            else lhi=lmid;
          }
          var lineEnd=llo;
          if(rStart.bottom>=band.t&&rStart.top<=band.b){
            var lineStr=s.slice(pos,lineEnd).replace(/\s+$/,'');
            if(!pre)lineStr=lineStr.replace(/\s+/g,' ');
            if(lineStr)x.fillText(lineStr,rStart.left,rStart.top+asc);
          }
          pos=lineEnd;
        }
      }
    }
    if(needClip){x.restore();st.font='';st.fill='';}
  }
  function walk(x,el,band,op,st){
    if(st.n>500||el===nav||(el.id&&el.id.indexOf('lq-gl')===0))return;
    /* 先用几何包围盒剔除屏幕外及 display:none 元素，避免对不可见节点调用 getComputedStyle */
    var r=el.getBoundingClientRect();
    if(r.right<band.l||r.left>band.r||r.bottom<band.t||r.top>band.b)return;
    var cs=getComputedStyle(el);
    if(cs.display==='none'||cs.visibility==='hidden')return;
    var o=parseFloat(cs.opacity);if(o===0)return;op*=isNaN(o)?1:o;
    st.n++;paintBox(x,el,cs,r,op,st);
    for(var c=el.firstChild;c;c=c.nextSibling){
      if(c.nodeType===1)walk(x,c,band,op,st);else if(c.nodeType===3)paintText(x,c,cs,r,band,op,st);
    }
  }
  function paintItems(cr,root,K){
    var w=Math.max(1,Math.ceil(cr.width*K)),h=Math.max(1,Math.ceil(cr.height*K));
    if(itemsC.width!==w||itemsC.height!==h){itemsC.width=w;itemsC.height=h;}
    IW=w;IH=h;var x=itemsX;x.setTransform(1,0,0,1,0,0);x.clearRect(0,0,w,h);
    var kx=w/cr.width,ky=h/cr.height;x.setTransform(kx,0,0,ky,-cr.left*kx,-cr.top*ky);
    x.textBaseline='alphabetic';
    var st={n:0,font:'',fill:''};
    if(root)walk(x,root,{l:cr.left,r:cr.right,t:cr.top,b:cr.bottom},1,st);
    x.globalAlpha=1;
    gl.activeTexture(gl.TEXTURE0);gl.bindTexture(gl.TEXTURE_2D,tI);
    gl.pixelStorei(gl.UNPACK_PREMULTIPLY_ALPHA_WEBGL,true);gl.pixelStorei(gl.UNPACK_FLIP_Y_WEBGL,false);
    try{
      if(texW===w&&texH===h){gl.texSubImage2D(gl.TEXTURE_2D,0,0,0,gl.RGBA,gl.UNSIGNED_BYTE,itemsC);}
      else{gl.texImage2D(gl.TEXTURE_2D,0,gl.RGBA,gl.RGBA,gl.UNSIGNED_BYTE,itemsC);texW=w;texH=h;}
    }catch(e){   /* 跨域图片污染了画布：清掉缓存里的图片再来一次 */
      for(var k in cache){cache[k].ok=false;cache[k].bad=true;}
      x.setTransform(1,0,0,1,0,0);x.clearRect(0,0,w,h);
      gl.texImage2D(gl.TEXTURE_2D,0,gl.RGBA,1,1,0,gl.RGBA,gl.UNSIGNED_BYTE,new Uint8Array([0,0,0,0]));
      texW=1;texH=1;
    }
    contentVer++;
  }

  /* ---------------- 渲染 ---------------- */
  function render(){
    if(!running||!nav||!isActive())return;
    var nr=nav.getBoundingClientRect();if(nr.width<2||nr.height<2){lastNr=null;return;}      /* 导航不可见（聊天页 / 桌面端） */
    var cr=cv.getBoundingClientRect();if(cr.width<2)return;
    lastNr=nr;
    D=Math.min(window.devicePixelRatio||1,maxD);
    var w=Math.round(cr.width*D),h=Math.round(cr.height*D);
    var resized=false;
    if(cv.width!==w||cv.height!==h){cv.width=w;cv.height=h;gl.viewport(0,0,w,h);resized=true;}
    CW=cr.width;CH=cr.height;
    if(calib<5&&!window.LQ_NOGUARD)until=Math.max(until,performance.now()+200);
    var p0=performance.now();
    var prevKey=curKey;
    applyBake();
    /* 内容纹理仅在底层 DOM/滚动/标签/尺寸/清晰度真正变化时重绘，气泡滑动或拖动期间直接复用纹理 */
    var clr=Math.max(0,Math.min(1,P.clear/100)),maxK=D;
    var K=Math.round((0.50+clr*(maxK-0.50))*20)/20;
    var root=cfg.root();
    var crKey=(cr.left|0)+','+(cr.top|0)+','+(cr.width|0)+','+(cr.height|0);
    var didPaint=false;
    if(contentDirty||root!==lastRoot||crKey!==lastCrKey||K!==lastClrK){
      contentDirty=false;lastRoot=root;lastCrKey=crKey;lastClrK=K;
      paintItems(cr,root,K);
      didPaint=true;
    }
    var p1=performance.now();
    var x0=nr.left-cr.left,y0=nr.top-cr.top,nw=nr.width,nh=nr.height;
    var pp=ptr||[nw*.3,0],n=1;
    grBuf[0]=x0;grBuf[1]=y0;grBuf[2]=nw;grBuf[3]=nh;
    giBuf[0]=cfg.radius(nr);giBuf[1]=pp[0];giBuf[2]=pp[1];giBuf[3]=P.str;
    var bx0=x0,by0=y0,bx1=x0+nw,by1=y0+nh;
    var bx=0,by=0,bw=0,bh=0,dragging=false;
    if(cfg.bubble){
      if(!cachedBi||!cachedBi.isConnected||!nav.contains(cachedBi))cachedBi=nav.querySelector('.mob-nav-ind > i');
      if(cachedBi){
        var br=cachedBi.getBoundingClientRect();
        dragging=cachedBi.parentNode.classList.contains('dragging');
        if(br.width>4&&br.height>4){
          bx=br.left-cr.left;by=br.top-cr.top;bw=br.width;bh=br.height;
          grBuf[4]=bx;grBuf[5]=by;grBuf[6]=bw;grBuf[7]=bh;
          var bpx=ptr?(ptr[0]-(bx-x0)):(bw*.3),bpy=ptr?(ptr[1]-(by-y0)):0;
          giBuf[4]=bh*.5;giBuf[5]=bpx;giBuf[6]=bpy;giBuf[7]=dragging?P.str*BUB_K*1.3:P.str*BUB_K;
          n=2;
          if(bx<bx0)bx0=bx;if(by<by0)by0=by;if(bx+bw>bx1)bx1=bx+bw;if(by+bh>by1)by1=by+bh;
        }
      }
    }
    var vw=innerWidth,vh=lqViewH();
    /* 如果本帧所有输入状态与上一帧完全一致，直接跳过重复 GPU 绘制 */
    if(!didPaint&&!resized&&curKey===prevKey&&lastDraw&&(calib>=5||window.LQ_NOGUARD)){
      if(lastDraw[0]===contentVer&&lastDraw[1]===x0&&lastDraw[2]===y0&&lastDraw[3]===nw&&lastDraw[4]===nh&&
         lastDraw[5]===pp[0]&&lastDraw[6]===pp[1]&&lastDraw[7]===P.str&&lastDraw[8]===clr&&lastDraw[9]===n&&
         lastDraw[10]===bx&&lastDraw[11]===by&&lastDraw[12]===bw&&lastDraw[13]===bh&&lastDraw[14]===(dragging?1:0)&&
         lastDraw[15]===cr.left&&lastDraw[16]===cr.top&&lastDraw[17]===vw&&lastDraw[18]===vh&&lastDraw[19]===curBgBlur){
        return;
      }
    }
    if(!lastDraw)lastDraw=new Float64Array(20);
    lastDraw[0]=contentVer;lastDraw[1]=x0;lastDraw[2]=y0;lastDraw[3]=nw;lastDraw[4]=nh;
    lastDraw[5]=pp[0];lastDraw[6]=pp[1];lastDraw[7]=P.str;lastDraw[8]=clr;lastDraw[9]=n;
    lastDraw[10]=bx;lastDraw[11]=by;lastDraw[12]=bw;lastDraw[13]=bh;lastDraw[14]=dragging?1:0;
    lastDraw[15]=cr.left;lastDraw[16]=cr.top;lastDraw[17]=vw;lastDraw[18]=vh;lastDraw[19]=curBgBlur;
    /* 计算紧贴弹丸+气泡的 NDC 绘制范围（含 2.5px 抗锯齿余量），跳过四周 24px 透明留白 */
    var pad=2.5,qx0=Math.max(0,bx0-pad),qy0=Math.max(0,by0-pad),qx1=Math.min(CW,bx1+pad),qy1=Math.min(CH,by1+pad);
    var nx0=(qx0*D/w)*2-1,nx1=(qx1*D/w)*2-1,ny0=1-(qy1*D/h)*2,ny1=1-(qy0*D/h)*2;
    gl.useProgram(prog);
    gl.uniform4f(U.Q,nx0,ny0,nx1,ny1);
    gl.uniform2f(U.R,w,h);gl.uniform2f(U.O,cr.left,cr.top);
    gl.uniform2f(U.invVP,1/Math.max(1,vw),1/Math.max(1,vh));
    gl.uniform2f(U.invR,D/w,D/h);
    gl.uniform1f(U.D,D);gl.uniform1f(U.clr,clr);gl.uniform1i(U.N,n);
    gl.uniform4fv(U['gr[0]'],grBuf);gl.uniform4fv(U['gi[0]'],giBuf);
    gl.clearColor(0,0,0,0);gl.clear(gl.COLOR_BUFFER_BIT);
    gl.drawArrays(gl.TRIANGLES,0,6);
    if(calib<5&&!window.LQ_NOGUARD){
      /* 性能熔断：跳过首帧预热后测 4 帧耗时；太慢先降分辨率，再不行就退回新潮底栏 */
      gl.readPixels(0,0,1,1,gl.RGBA,gl.UNSIGNED_BYTE,calPx);
      if(calib>0)calSum+=performance.now()-p1;
      calib++;
      if(calib===5){var avg=calSum/4;calib=0;calSum=0;
        if(avg>16&&maxD>1){maxD=1;cv.width=1;calib=0;}
        else if(avg>45){fail('这台设备 GPU 太慢（'+avg.toFixed(0)+'ms/帧）');return;}
        else calib=99;}
    }
    if(LQ_PROF){gl.readPixels(0,0,1,1,gl.RGBA,gl.UNSIGNED_BYTE,calPx);var p2=performance.now();prof.n++;prof.paint+=p1-p0;prof.draw+=p2-p1;(prof.list=prof.list||[]).push(+(p2-p1).toFixed(1));}
  }
  function tick(now){
    raf=0;if(!running||!isActive())return;
    var busy=now<until;
    if(dirty||busy){dirty=false;try{render();}catch(e){console.warn('[LQ] render',e);fail('render');return;}}
    if(busy)raf=requestAnimationFrame(tick);
  }
  function schedule(){if(running&&!raf&&isActive())raf=requestAnimationFrame(tick);}
  function kick(ms,repaint){
    if(repaint)contentDirty=true;
    if(!isActive())return;
    until=Math.max(until,performance.now()+(ms||700));
    dirty=true;schedule();
  }

  /* ---------------- 生命周期 ---------------- */
  function fail(why){
    if(why)console.warn('[LQ:'+cfg.canvasId+'] 回退到普通样式：'+why);
    failed=true;teardown();layoutOff();
  }
  function teardown(){
    running=false;if(raf){cancelAnimationFrame(raf);raf=0;}
    document.documentElement.classList.remove(cfg.cls);
    if(cv&&cv.parentNode)cv.parentNode.removeChild(cv);
    cv=null;gl=null;prog=null;tI=tBg=null;curKey='';texW=0;texH=0;lastRoot=null;lastCrKey='';lastClrK=-1;lastNr=null;cachedBi=null;lastDraw=null;
  }
  function start(){
    if(running||failed||!enabled)return;
    nav=cfg.host();if(!nav||nav.getBoundingClientRect().width<2||!mq.matches)return;
    if(!BGB.ready){BGB.whenReady(function(ok){if(ok)start();else fail('背景图无法读取像素（直连被跨域拦截且代理不可用）');},true);return;}
    if(!initGL()){fail('WebGL 不可用');return;}
    nav.insertBefore(cv,nav.firstChild);
    applyBake();
    running=true;contentDirty=true;lastDraw=null;
    document.documentElement.classList.add(cfg.cls);
    kick(700,true);
  }
  function loadParams(){
    try{
      if(localStorage.getItem(KEY_VER)!==LQ_VER){
        P.str=LQ_DEF.str;P.clear=LQ_DEF.clear;
        localStorage.setItem(KEY_VER,LQ_VER);
        localStorage.setItem(KEY_STR,String(P.str));
        localStorage.setItem(KEY_CLR,String(P.clear));
      }else{
        var a=parseFloat(localStorage.getItem(KEY_STR)),b=parseFloat(localStorage.getItem(KEY_CLR));
        if(isFinite(a))P.str=Math.max(0,Math.min(180,a));
        if(isFinite(b))P.clear=Math.max(0,Math.min(100,b));
      }
    }catch(e){}
    syncLqVars();
  }
  function setParams(o){
    if(o&&isFinite(o.str))P.str=Math.max(0,Math.min(180,+o.str));
    if(o&&isFinite(o.clear))P.clear=Math.max(0,Math.min(100,+o.clear));
    try{localStorage.setItem(KEY_VER,LQ_VER);localStorage.setItem(KEY_STR,String(P.str));localStorage.setItem(KEY_CLR,String(P.clear));}catch(e){}
    syncLqVars();
    kick(300);
  }
  /* ---------------- 布局（仅聊天输入框用）：输入框悬浮在消息列表上方，列表内容才会从玻璃下面滚过 ----------------
     JS 只负责量出输入框 / 引用条的高度写成 CSS 变量，列表底部据此留白；真正的定位在 style.css 的 html.lqi 规则里 */
  var lay={on:false,ro:null,h:-1,q:-1};
  function layoutOn(){
    if(!cfg.layoutCls||lay.on||!mq.matches)return;lay.on=true;
    document.documentElement.classList.add(cfg.layoutCls);
    var ach=document.getElementById('ach'),box=document.getElementById('cmsgs'),ci=cfg.host(),qb=document.getElementById('quote-bar');
    function upd(){
      if(!ach||!ci)return;
      var h=Math.round(ci.getBoundingClientRect().height),qh=0;
      if(qb&&qb.style.display!=='none'){qh=Math.round(qb.getBoundingClientRect().height);if(qh>0)qh+=8;}
      if(h===lay.h&&qh===lay.q)return;
      var d=box?box.scrollHeight-box.scrollTop-box.clientHeight:999;     /* 变化前是否贴着底部 */
      lay.h=h;lay.q=qh;
      if(h>0)ach.style.setProperty('--lqi-h',h+'px');
      ach.style.setProperty('--lqi-q',qh+'px');
      if(box&&d<140)box.scrollTop=box.scrollHeight;                        /* 输入框变高（多行）时保持贴底 */
    }
    if(window.ResizeObserver){lay.ro=new ResizeObserver(upd);if(ci)lay.ro.observe(ci);if(qb)lay.ro.observe(qb);}
    upd();
  }
  function layoutOff(){
    if(!lay.on)return;lay.on=false;
    document.documentElement.classList.remove(cfg.layoutCls);
    if(lay.ro){lay.ro.disconnect();lay.ro=null;}
    var ach=document.getElementById('ach');if(ach){ach.style.removeProperty('--lqi-h');ach.style.removeProperty('--lqi-q');}
    lay.h=lay.q=-1;
  }
  function relatesToRoot(t){
    if(!t)return true;
    if(nav&&(t===nav||(t.nodeType===1&&nav.contains(t))))return false;
    var root=cfg.root();
    if(!root)return true;
    return t===document||t===root||(t.nodeType===1&&(root.contains(t)||t.contains(root)));
  }
  function enable(){
    if(enabled)return;enabled=true;failed=false;calib=0;calSum=0;maxD=2;loadParams();layoutOn();
    nav=cfg.host();
    var ro=window.ResizeObserver?new ResizeObserver(function(){if(!running)start();else{contentDirty=true;dirty=true;schedule();}}):null;
    if(ro&&nav){ro.observe(nav);observers.push(ro);}
    var mo=new MutationObserver(function(recs){
      if(!running||!isActive())return;
      var root=cfg.root();
      for(var i=0;i<recs.length;i++){
        var t=recs[i].target;
        if(nav&&(t===nav||nav.contains(t)))continue;
        if(root&&t!==root&&!root.contains(t)&&!t.contains(root))continue;
        contentDirty=true;dirty=true;schedule();
        return;
      }
    });
    var app=document.getElementById('app')||document.body;
    mo.observe(app,{childList:true,subtree:true,characterData:true,attributes:true,attributeFilter:['class','style','src']});observers.push(mo);
    on(document,'scroll',function(e){
      if(!running||!isActive())return;
      if(!relatesToRoot(e.target))return;
      contentDirty=true;dirty=true;schedule();
    },{passive:true,capture:true});
    on(document,'load',function(e){
      if(!running||!isActive())return;
      if(!relatesToRoot(e.target))return;
      contentDirty=true;dirty=true;schedule();
    },true);
    on(window,'resize',function(){
      if(!mq.matches){if(running)teardown();layoutOff();return;}
      layoutOn();
      if(!running){start();return;}
      curKey='';lastNr=null;applyBake();kick(400,true);});
    on(document,'pointermove',function(e){
      if(!nav||!running||!isActive())return;
      var b=lastNr;if(!b)return;
      if(e.clientY>=b.top-30&&e.clientY<=b.bottom+30){
        ptr=[e.clientX-b.left,e.clientY-b.top];
        dirty=true;schedule();
      }
    },{passive:true});
    on(document,'pointerdown',function(e){
      if(!nav||!running||!isActive())return;
      var t=e.target;
      if(t&&(t===nav||nav.contains(t))){
        var b=lastNr;
        if(b)ptr=[e.clientX-b.left,e.clientY-b.top];
        kick(360);
      }else if(lastNr&&e.clientY>=lastNr.top-40&&e.clientY<=lastNr.bottom+40){
        contentDirty=true;dirty=true;schedule();
      }
    },{passive:true,capture:true});
    on(document,'pointerup',function(e){
      if(!nav||!running||!isActive())return;
      var t=e.target;
      if(lastNr&&!(t&&(t===nav||nav.contains(t)))&&e.clientY>=lastNr.top-40&&e.clientY<=lastNr.bottom+40){
        contentDirty=true;dirty=true;schedule();
      }
    },{passive:true,capture:true});
    on(document,'transitionend',function(e){
      if(!running||!isActive())return;
      if(nav&&(e.target===nav||nav.contains(e.target))){dirty=true;schedule();return;}
      if(!relatesToRoot(e.target))return;
      contentDirty=true;dirty=true;schedule();
    },true);
    start();
  }
  function disable(){
    if(!enabled)return;enabled=false;
    observers.forEach(function(o){o.disconnect();});observers=[];
    listeners.forEach(function(l){l[0].removeEventListener(l[1],l[2],l[3]);});listeners=[];
    teardown();layoutOff();failed=false;
  }
  return {enable:enable,disable:disable,kick:kick,setParams:setParams,params:function(){loadParams();return {str:P.str,clear:P.clear};},get on(){return running;},prof:prof,_dbg:function(){return {running:running,failed:failed,bg:BGB.ready,baked:curKey};}};
}

/* 手机端底部导航「弹丸」 */
var LQ=makeLQ({
  canvasId:'lq-gl', cls:'lq-on', bubble:true,
  active:function(){return !document.documentElement.classList.contains('chat-open');},
  host:function(){return document.getElementById('mob-nav');},
  radius:function(r){return r.height/2;},
  root:function(){var t=(window.S&&window.S.tab)||'chats';return document.getElementById('v-'+t)||document.getElementById('app');},
  bgTab:function(){var t=(window.S&&window.S.tab)||'chats';return (t==='contacts'||t==='moments'||t==='me')?t:'chats';}
});
/* 手机端聊天输入框：悬浮在消息列表上方，折射从下面滚过的消息文字。
   背景：「聊天页背景模糊」打开 → 折射预模糊壁纸（与页面背景一致）；关闭 → 折射清晰的原壁纸 */
var LQI=makeLQ({
  canvasId:'lq-gl-in', cls:'lqi-on', layoutCls:'lqi', bubble:false,
  active:function(){return document.documentElement.classList.contains('chat-open');},
  host:function(){return document.querySelector('#ach .cinput');},
  radius:function(r){return Math.min(26,r.height/2);},
  root:function(){return document.getElementById('cmsgs');},
  bgTab:function(){return document.documentElement.classList.contains('chat-blur')?'chats':'raw';}
});

/* ============================================================
   UI 风格切换（简洁 / 新潮）
   - 选择结果保存在 localStorage，index.php 头部会先行应用避免闪屏
   - 新潮模式仅改变装饰层（背景/容器/按钮/气泡/高亮），文字颜色保持
     原有深浅搭配，确保所有文字清晰可读
   ============================================================ */
var UI_MODE_KEY = 'ilyk_ui_mode';
function getUiMode(){
  try{ var v = localStorage.getItem(UI_MODE_KEY); return (v === 'simple' || v === 'modern' || v === 'liquid') ? v : 'liquid'; }catch(e){ return 'liquid'; }
}
/* 聊天页背景模糊（全局，默认关闭）与「聊天输入框液态玻璃」（液态玻璃模式下，默认开启） */
var CHATBLUR_KEY='ilyk_chat_blur', LQIN_KEY='ilyk_lq_input';
function chatBlurOn(){ try{ return localStorage.getItem(CHATBLUR_KEY)==='1'; }catch(e){ return false; } }
function lqInputOn(){ try{ return localStorage.getItem(LQIN_KEY)!=='0'; }catch(e){ return true; } }
function applyChatBlur(on){ document.documentElement.classList.toggle('chat-blur', !!on); LQI.kick(400); }
function uiModeDesc(mode){
  return mode === 'liquid' ? '液态玻璃 · 新潮 + 底栏 WebGL 折射' : (mode === 'modern' ? '新潮 · 玻璃拟态渐变' : '简洁 · 默认清爽风格');
}
function applyUiMode(mode){
  mode = (mode === 'modern' || mode === 'liquid') ? mode : 'simple';
  try{ localStorage.setItem(UI_MODE_KEY, mode); }catch(e){}
  /* 液态玻璃 = 新潮的全部样式 + 底栏折射：data-ui 仍是 modern，另加 liquid 类 */
  if(mode !== 'simple') document.documentElement.setAttribute('data-ui','modern');
  else document.documentElement.removeAttribute('data-ui');
  document.documentElement.classList.toggle('liquid', mode === 'liquid');
  /* 新潮 / 液态玻璃：手机端预烘焙背景（容器不再每帧做整屏模糊）；液态玻璃再加底栏 WebGL 折射 */
  if(mode === 'simple') BGB.disable(); else BGB.enable({proxy: mode === 'liquid'});   /* 只有液态玻璃（需要像素）才允许走服务器代理 */
  if(mode === 'liquid') LQ.enable(); else LQ.disable();
  if(mode === 'liquid' && lqInputOn()) LQI.enable(); else LQI.disable();
  var desc = document.getElementById('settings-ui-desc');
  if(desc) desc.textContent = uiModeDesc(mode);
  var cards = document.querySelectorAll('#ui-mode-ov .uimode-card');
  for(var i = 0; i < cards.length; i++){
    cards[i].classList.toggle('on', cards[i].getAttribute('data-mode') === mode);
  }
  syncLqPanel(mode);
}
/* 液态玻璃调节面板：只在选中液态玻璃时显示，滑块读写 LQ 参数 */
function syncLqPanel(mode){
  var cbr = document.getElementById('chatblur-row'), cbs = document.getElementById('chatblur-sw');
  if(cbr) cbr.style.display = (mode !== 'simple') ? 'flex' : 'none';
  if(cbs) cbs.checked = chatBlurOn();
  var pn = document.getElementById('lq-tune'); if(!pn) return;
  pn.style.display = (mode === 'liquid') ? 'block' : 'none';
  if(mode !== 'liquid') return;
  var lis = document.getElementById('lqin-sw'); if(lis) lis.checked = lqInputOn();
  var p = LQ.params(), a = document.getElementById('lq-str'), b = document.getElementById('lq-clr');
  if(a){ a.value = p.str; document.getElementById('lq-str-v').textContent = Math.round(p.str); }
  if(b){ b.value = p.clear; document.getElementById('lq-clr-v').textContent = lqClearLabel(p.clear); }
}
function lqClearLabel(v){
  v = Math.round(+v);
  var tag = v < 20 ? '磨砂雾感' : (v < 45 ? '微雾玻璃' : (v < 70 ? '清润玻璃' : (v < 90 ? '水感透亮' : '极清如水')));
  return tag + ' · ' + v + '%';
}
function openUiMode(){
  applyUiMode(getUiMode());
  openOv('ui-mode-ov');
}
(function initUiMode(){
  var m = getUiMode();
  LQ.params();
  if(m !== 'simple') document.documentElement.setAttribute('data-ui','modern');
  document.documentElement.classList.toggle('liquid', m === 'liquid');
  document.documentElement.classList.toggle('chat-blur', chatBlurOn());
  if(m !== 'simple') BGB.enable({proxy: m === 'liquid'});
  if(m === 'liquid') LQ.enable();
  if(m === 'liquid' && lqInputOn()) LQI.enable();
  var desc = document.getElementById('settings-ui-desc');
  if(desc) desc.textContent = uiModeDesc(m);
})();
(function bindUiMode(){
  var btn = document.getElementById('settings-ui-btn');
  if(btn) btn.onclick = openUiMode;
  var ov = document.getElementById('ui-mode-ov');
  if(!ov) return;
  ov.addEventListener('click', function(e){
    if(e.target === ov){ closeOv('ui-mode-ov'); return; }
    var card = e.target.closest('.uimode-card');
    if(card) applyUiMode(card.getAttribute('data-mode'));
  });
  var dbgBtn = document.getElementById('pwa-dbg-btn');
  if(dbgBtn) dbgBtn.addEventListener('click', function(){ closeOv('ui-mode-ov'); setTimeout(function(){ PWAFit.panel(); }, 250); });
  var sa = document.getElementById('lq-str'), sb = document.getElementById('lq-clr'), rs = document.getElementById('lq-reset');
  if(sa) sa.addEventListener('input', function(){
    document.getElementById('lq-str-v').textContent = Math.round(sa.value); LQ.setParams({str: +sa.value}); LQI.kick(300); });
  if(sb) sb.addEventListener('input', function(){
    document.getElementById('lq-clr-v').textContent = lqClearLabel(sb.value); LQ.setParams({clear: +sb.value}); LQI.kick(300); });
  if(rs) rs.addEventListener('click', function(){ LQ.setParams({str: LQ_DEF.str, clear: LQ_DEF.clear}); LQI.kick(300); syncLqPanel('liquid'); });
  var cbs = document.getElementById('chatblur-sw');
  if(cbs) cbs.addEventListener('change', function(){
    try{ localStorage.setItem(CHATBLUR_KEY, cbs.checked ? '1' : '0'); }catch(e){}
    applyChatBlur(cbs.checked); });
  var lis = document.getElementById('lqin-sw');
  if(lis) lis.addEventListener('change', function(){
    try{ localStorage.setItem(LQIN_KEY, lis.checked ? '1' : '0'); }catch(e){}
    if(lis.checked && getUiMode() === 'liquid') LQI.enable(); else LQI.disable(); });
})();

/* ============================================================ 朋友圈全局可见设置（不让谁看 / 只让谁看） ============================================================ */
var MPriv = { deny: [], allow: [], tab: 'deny', srch: null };

function mprivTabs() {
    document.getElementById('mpriv-tab-deny').classList.toggle('on', MPriv.tab === 'deny');
    document.getElementById('mpriv-tab-allow').classList.toggle('on', MPriv.tab === 'allow');
}

function renderMPrivList() {
    var box = document.getElementById('mpriv-list');
    var arr = MPriv.tab === 'deny' ? MPriv.deny : MPriv.allow;
    if (!arr.length) {
        box.innerHTML = '<div class="empty-s" style="height:86px"><div class="ei">' + (MPriv.tab === 'deny' ? '🚫' : '✅') + '</div><p>' +
            (MPriv.tab === 'deny' ? '还没有添加"不让谁看"的人' : '还没有添加"只让谁看"的人') + '</p></div>';
        return;
    }
    box.innerHTML = arr.map(function (u, i) {
        var a = avS(u, '34px', '34px', '15px', '8px');
        return '<div class="fri" style="padding:8px 10px">' +
            '<div style="' + a.sty + '">' + a.em + '</div>' +
            '<div class="fri-info"><div class="fri-name">' + esc(dispName(u)) + '</div>' +
            '<div class="fri-sub">@' + esc(u.account_id) + '</div></div>' +
            '<button class="brej" data-mpriv-rm="' + i + '">移除</button></div>';
    }).join('');
}

function renderMPrivFriends() {
    var sel = document.getElementById('mpriv-friend-sel');
    var cur = MPriv.tab === 'deny' ? MPriv.deny : MPriv.allow;
    var ids = cur.map(function (u) { return u.id; });
    var avail = (S.friends || []).filter(function (f) { return ids.indexOf(f.id) < 0; });
    var html = '<option value="">从好友中选择…</option>';
    avail.forEach(function (f) {
        html += '<option value="' + f.id + '">' + esc(dispName(f)) + ' (@' + esc(f.account_id) + ')</option>';
    });
    sel.innerHTML = html;
}

async function openMomentsPrivacy() {
    MPriv.srch = null;
    document.getElementById('mpriv-suid').value = '';
    document.getElementById('mpriv-src-card').classList.remove('on');
    var d = await call('/api/moments/privacy');
    if (d.error) { toast(d.error); return; }
    MPriv.deny = Array.isArray(d.deny) ? d.deny : [];
    MPriv.allow = Array.isArray(d.allow) ? d.allow : [];
    MPriv.tab = 'deny';
    mprivTabs(); renderMPrivList(); renderMPrivFriends();
    openOv('mpriv-ov');
}

function mprivSetTab(t) {
    MPriv.tab = t;
    MPriv.srch = null;
    document.getElementById('mpriv-suid').value = '';
    document.getElementById('mpriv-src-card').classList.remove('on');
    mprivTabs(); renderMPrivList(); renderMPrivFriends();
}

async function mprivSearch() {
    var q = document.getElementById('mpriv-suid').value.trim().toLowerCase();
    if (!q) { toast('请输入账号ID'); return; }
    var card = document.getElementById('mpriv-src-card');
    var d = await call('/api/users/search?q=' + encodeURIComponent(q));
    if (d.error) { card.classList.remove('on'); toast(d.error); return; }
    MPriv.srch = d;
    setAv('mpriv-src-av', d, '36px', '36px', '16px', '8px');
    document.getElementById('mpriv-src-name').textContent = d.username;
    document.getElementById('mpriv-src-id').textContent = '@' + d.account_id;
    var btn = document.getElementById('mpriv-src-add');
    var cur = MPriv.tab === 'deny' ? MPriv.deny : MPriv.allow;
    var other = MPriv.tab === 'deny' ? MPriv.allow : MPriv.deny;
    if (cur.some(function (u) { return u.id === d.id; })) {
        btn.textContent = '已在名单'; btn.disabled = true;
    } else if (other.some(function (u) { return u.id === d.id; })) {
        btn.textContent = '在另一名单'; btn.disabled = true;
    } else {
        btn.textContent = '＋ 加入名单'; btn.disabled = false;
    }
    card.classList.add('on');
}

function mprivAddUser(u) {
    if (!u || !u.id) return;
    /* 同一个人只允许出现在一个名单里 */
    MPriv.deny = MPriv.deny.filter(function (x) { return x.id !== u.id; });
    MPriv.allow = MPriv.allow.filter(function (x) { return x.id !== u.id; });
    var item = { id: u.id, account_id: u.account_id || '', username: u.username || '', avatar: u.avatar || '', gender: u.gender || '', remark: u.remark || '' };
    (MPriv.tab === 'deny' ? MPriv.deny : MPriv.allow).push(item);
    MPriv.srch = null;
    document.getElementById('mpriv-suid').value = '';
    document.getElementById('mpriv-src-card').classList.remove('on');
    renderMPrivList(); renderMPrivFriends();
    toast('已加入「' + (MPriv.tab === 'deny' ? '不让谁看' : '只让谁看') + '」名单');
}

async function mprivSave() {
    var btn = document.getElementById('mpriv-save');
    btn.disabled = true; btn.textContent = '保存中…';
    var d = await call('/api/moments/privacy', 'PUT', {
        deny: MPriv.deny.map(function (u) { return u.id; }),
        allow: MPriv.allow.map(function (u) { return u.id; })
    });
    btn.disabled = false; btn.textContent = '保 存';
    if (d.error) { toast(d.error); return; }
    closeOv('mpriv-ov');
    toast('朋友圈可见设置已保存');
    /* 正在浏览的页面即时刷新 */
    if (document.getElementById('v-moments').classList.contains('on')) loadMoments();
    if (document.getElementById('user-moments-ov').classList.contains('on')) loadUserMoments(false);
}

document.getElementById('settings-moments-btn').onclick = openMomentsPrivacy;
document.getElementById('mpriv-cancel').onclick = function () { closeOv('mpriv-ov'); };
document.getElementById('mpriv-save').onclick = mprivSave;
document.getElementById('mpriv-tab-deny').onclick = function () { mprivSetTab('deny'); };
document.getElementById('mpriv-tab-allow').onclick = function () { mprivSetTab('allow'); };
document.getElementById('mpriv-search-btn').onclick = mprivSearch;
document.getElementById('mpriv-suid').addEventListener('keydown', function (e) { if (e.key === 'Enter') mprivSearch(); });
document.getElementById('mpriv-src-add').onclick = function () { mprivAddUser(MPriv.srch); };
document.getElementById('mpriv-friend-sel').onchange = function () {
    var id = parseInt(this.value, 10);
    if (!id) return;
    var f = (S.friends || []).find(function (x) { return x.id === id; });
    if (f) mprivAddUser(f);
    this.value = '';
};
document.getElementById('mpriv-list').addEventListener('click', function (e) {
    var b = e.target.closest('[data-mpriv-rm]');
    if (!b) return;
    var i = parseInt(b.dataset.mprivRm, 10);
    if (MPriv.tab === 'deny') MPriv.deny.splice(i, 1); else MPriv.allow.splice(i, 1);
    renderMPrivList(); renderMPrivFriends();
});

document.getElementById('pwd-cancel').onclick = function(){ closeOv('change-pwd-ov'); };
document.getElementById('pwd-save').onclick = doChangePwd;
document.getElementById('push-reauth-btn').onclick = async function(){
  var btn = this;
  var origTxt = btn.textContent;
  btn.disabled = true; btn.textContent = '正在请求…';
  try{
    if(Notification.permission === 'denied'){
      toast('权限已被拒绝，请按下方指南手动重置', 5000);
      btn.disabled = false; btn.textContent = origTxt; return;
    }
    var p = await Notification.requestPermission();
    if(p !== 'granted'){ toast('未授权'); btn.disabled = false; btn.textContent = origTxt; return; }
    var reg = await navigator.serviceWorker.register('/sw.js', { updateViaCache: 'none' });
    await reg.update();
    var oldSub = await reg.pushManager.getSubscription();
    if(oldSub) await oldSub.unsubscribe();
    var raw = VAPID_PUBLIC_KEY;
    var pad = '='.repeat((4 - raw.length % 4) % 4);
    var b64 = (raw + pad).replace(/-/g, '+').replace(/_/g, '/');
    var bin = atob(b64), key = new Uint8Array(bin.length);
    for(var i = 0; i < bin.length; i++) key[i] = bin.charCodeAt(i);
    var sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
    await call('/api/push/subscribe', 'POST', sub.toJSON());
    toast('通知已重新授权');
    renderPushStatus();
  }catch(e){
    toast('授权失败：' + (e.message || e), 5000);
  }
  btn.disabled = false; btn.textContent = origTxt;
};

/* ===== 覆盖：消息页黄色通知提示 → 跳通知设置弹窗 + 自动触发重新授权 ===== */
(function(){ var btn = document.getElementById('push-notice-btn'); if(!btn) return; btn.onclick = function() { var ua = navigator.userAgent.toLowerCase(); var isIOS = /iphone|ipad|ipod/.test(ua); var isSA = window.matchMedia('(display-mode:standalone)').matches || window.navigator.standalone; var needGuide = isIOS && !isSA && Notification.permission !== 'granted'; switchTab('me'); setTimeout(function(){ openOv('push-settings-ov'); renderPushStatus(); loadPushGuide(); if(!needGuide){ /* 自动帮用户点「重新授权通知」按钮 */ var rb = document.getElementById('push-reauth-btn'); if(rb && Notification.permission !== 'denied') rb.click(); } }, 250); }; })();


/* ===== 显示设置入口 ===== */
(function(){
  var el = document.getElementById('settings-entry');
  if(el) el.style.display = 'flex';
})();

/* ============================================================
   头像点击 → 资料卡
   ============================================================ */
(function(){
  var cmsgs = document.getElementById('cmsgs');
  if(!cmsgs) return;
  cmsgs.addEventListener('click', function(e){
    var mav = e.target.closest('.mav');
    if(!mav) return;
    var wrap = mav.closest('.mwrap');
    if(!wrap) return;
    var mid = parseInt(wrap.dataset.mid, 10);
    if(!mid) return;
    var msg = (S.msgs || []).find(function(x){ return x.id === mid; });
    if(!msg) return;
    if(msg.sender_id) showProfile(msg.sender_id);
  }, true);
})();

/* ============================================================
   时间标签点击 → 展开完整年月日时分秒 + 所有气泡显示精确时间
   5 分钟分段
   ============================================================ */
function fmtFullDate(u){
  var d = new Date(u * 1000);
  var wk = ['日','一','二','三','四','五','六'][d.getDay()];
  var p = function(n){ return ('0' + n).slice(-2); };
  return d.getFullYear() + '年' + (d.getMonth() + 1) + '月' + d.getDate() + '日 星期' + wk + ' ' + p(d.getHours()) + ':' + p(d.getMinutes()) + ':' + p(d.getSeconds());
}

/* 覆盖 renderMsgs：5 分钟分段 + 带 data-mt-ts 与 data-mt-base */
function renderMsgs(scroll){
  var box = document.getElementById('cmsgs');
  var html = '';
  if(S.more) html += '<div class="lmbtn"><button id="load-more">加载更多</button></div>';
  var lastTs = 0, GAP = 5 * 60;
  S.msgs.forEach(function(m, i){
    var ts = parseInt(m.created_at, 10) || 0;
    if(i === 0 || (ts - lastTs) > GAP){
      html += '<div class="mt"><span data-mt-ts="' + ts + '" data-mt-base="' + fmtT(ts) + '">' + fmtT(ts) + '</span></div>';
    }
    lastTs = ts;
    html += renderMsg(m);
  });
  box.innerHTML = html;
  if(scroll) box.scrollTop = box.scrollHeight;
}

/* 点击时间标签：切换完整时间 + 所有气泡展开 */
document.getElementById('cmsgs').addEventListener('click', function(e){
  var mt = e.target.closest('.mt span[data-mt-ts]');
  if(!mt) return;
  var anyOn = document.querySelector('#cmsgs .mwrap.show-time');
  var toExpand = !anyOn;
  document.querySelectorAll('#cmsgs .mt span[data-mt-ts]').forEach(function(sp){
    var ts2 = parseInt(sp.dataset.mtTs, 10);
    var bt = sp.dataset.mtBase || fmtT(ts2);
    sp.textContent = toExpand ? fmtFullDate(ts2) : bt;
  });
  document.querySelectorAll('#cmsgs .mwrap').forEach(function(x){ x.classList.toggle('show-time', toExpand); });
});

/* 点击气泡：只展开该条精确时间 */
document.getElementById('cmsgs').addEventListener('click', function(e){
  var bubble = e.target.closest('.mb');
  if(!bubble) return;
  var w = bubble.closest('.mwrap');
  if(!w) return;
  document.querySelectorAll('.mwrap.show-time').forEach(function(x){ if(x !== w) x.classList.remove('show-time'); });
  w.classList.toggle('show-time');
});

/* 在 renderMsg 里补 m-exact-time 和 mav 上的 data-muid */
(function(){
  var orig = window.renderMsg;
  if(typeof orig !== 'function') return;
  window.renderMsg = function(m){
    var html = orig(m);
    if(!html) return html;
    if(html.indexOf('m-exact-time') < 0){
      var ts = parseInt(m.created_at, 10) || 0;
      html = html.replace(
        /(<div class="m-content">[\s\S]*?<\/div>)(<\/div><\/div>)$/,
        '$1<div class="m-exact-time">' + fmtF(ts) + '</div>$2'
      );
    }
    if(html.indexOf('data-muid') < 0){
      html = html.replace(/<div class="mav"([^>]*)>/g, '<div class="mav" data-muid="' + (m.sender_id || 0) + '"$1>');
    }
    return html;
  };
})();

/* ============================================================
   资料卡签名点击 → 展开完整签名
   ============================================================ */
(function(){
  var el = document.getElementById('pcard-bio');
  if(!el) return;
  el.style.cursor = 'pointer';
  el.onclick = function(){
    var bio = (S.pcUser && S.pcUser.bio) ? S.pcUser.bio : '';
    if(!bio.trim()) return;
    var dlg = document.getElementById('bio-detail-ov');
    if(!dlg){
      /* 如果弹窗不存在，动态创建 */
      var wrap = document.createElement('div');
      wrap.className = 'ov';
      wrap.id = 'bio-detail-ov';
      wrap.innerHTML = '<div class="modal"><div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px"><h3 style="margin:0">✍️ 个性签名详情</h3><button onclick="closeOv(\'bio-detail-ov\')" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2);line-height:1">✕</button></div><div class="bio-full-txt" id="bio-detail-content"></div><div class="mfoot"><button class="bsave" onclick="closeOv(\'bio-detail-ov\')">确 定</button></div></div>';
      document.body.appendChild(wrap);
    }
    document.getElementById('bio-detail-content').textContent = bio;
    openOv('bio-detail-ov');
  };
})();

/* ===== 个人资料卡 → 他人朋友圈主页 ===== */
var UM={uid:0,pg:1,data:[],more:false};
document.getElementById('pcard-moments').onclick=openUserMoments;
document.getElementById('my-moments-entry').onclick=function(){openMyMoments();};
document.getElementById('um-pub-btn').onclick=function(){closeOv('user-moments-ov');openPubMoment();};
/* 他人朋友圈"加载更多"分页 */
document.getElementById('um-list').addEventListener('click',function(e){
    var b=e.target.closest('#load-more-um');
    if(b){b.textContent='加载中…';UM.pg++;loadUserMoments(true);}
});
function openUserMoments(){
var u=S.pcUser;if(!u)return;
UM.uid=u.id;UM.pg=1;UM.data=[];UM.more=false;
document.getElementById('um-title').textContent=u.username+' 的朋友圈';
document.getElementById('um-pub-btn').style.display=(u.id===S.user.id)?'':'none';
document.getElementById('um-list').innerHTML='<div class="ldots"><span></span><span></span><span></span></div>';
  closeOv('profile-ov');
  openOv('user-moments-ov');
  applyUserMomentCover();
  loadUserMoments(false);
}

window.openMyMoments=function(){
S.pcUser=S.user;
openUserMoments();
};

async function loadUserMoments(append){
    if(!append)UM.pg=1;
    var d=await call('/api/moments?user_id='+UM.uid+'&page='+UM.pg);
    var box=document.getElementById('um-list');
    if(d.error){box.innerHTML='<div class="empty-s"><div class="ei">⚠️</div><p>'+esc(d.error)+'</p></div>';return;}
    if(!append)UM.data=d;else UM.data=UM.data.concat(d);
    UM.more=Array.isArray(d)&&d.length>=20;
    renderUserMoments();
}
function renderUserMoments(){
var box=document.getElementById('um-list');
var isMine=(UM.uid===S.user.id);
var headHtml='<div class="pinned-entry" onclick="openPinnedMoments()"><span class="pe-ico">📌</span><span class="pe-txt">'+(isMine?'置顶的朋友圈':'TA 的置顶')+'</span><span class="pe-arrow">›</span></div>';
if(!UM.data.length){box.innerHTML=headHtml+'<div class="empty-s"><div class="ei">🌐</div><p>暂无你可以查看的动态</p></div>';return;}
var html=UM.data.map(function(m){

    var av=avS(m.user,'42px','42px','18px','8px');
    var imgsHtml='';
    if(m.images && m.images.length > 0) {
        imgsHtml = '<div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:8px;">' + m.images.map(function(it){ return momentImgHtml(it,80,80); }).join('') + '</div>';
    }
    var likesHtml=m.likes.length>0?`<div class="moment-likes">♡ ${m.likes.map(esc).join(', ')}</div>`:'';
    var cmtsHtml=m.comments.map(c=>{
      var delCmt=(c.user_id===S.user.id||m.user.id===S.user.id)?` <span style="color:#D32F2F;cursor:pointer;font-size:11px;margin-left:4px;" onclick="deleteMomentComment(${m.id}, ${c.id})">删除</span>`:'';
      var imgHtml=momentCommentImgHtml(c.image);
      return `<div class="moment-cmt"><span class="cname" style="cursor:pointer" onclick="showProfile(${c.user_id})">${esc(c.username)}</span>: ${esc(c.content)}${imgHtml}${delCmt}</div>`;
    }).join('');
    var interacts=(likesHtml||cmtsHtml)?`<div class="moment-interacts">${likesHtml}${cmtsHtml}</div>`:'';
    var delBtn=m.user.id===S.user.id?`<button class="moment-act-btn" style="color:#D32F2F" onclick="deleteUMoment(${m.id})">删除</button>`:'';
var pinBtn=isMine?`<button class="moment-act-btn" style="color:${m.pinned?'#F59E0B':'var(--txt2)'}" onclick="togglePinMoment(${m.id})">📌 ${m.pinned?'取消置顶':'置顶'}</button>`:'';
var pinTag=m.pinned?'<div style="font-size:11px;color:#F59E0B;font-weight:700;margin-bottom:4px;">📌 已置顶</div>':'';
return `<div class="moment-card">${pinTag}<div class="moment-av" style="${av.sty};cursor:pointer" onclick="showProfile(${m.user.id})">${av.em}</div><div class="moment-body"><div class="moment-name" style="cursor:pointer;display:inline-block;" onclick="showProfile(${m.user.id})">${esc(m.user.username)}</div><div class="moment-txt">${renderBubble(m.content)}</div>${imgsHtml}<div class="moment-time-row"><span>${fmtT(m.created_at)}</span><div class="moment-acts">${pinBtn}${delBtn}<button class="moment-act-btn" onclick="likeUMoment(${m.id})">点赞</button><button class="moment-act-btn" onclick="commentUMoment(${m.id})">评论</button></div></div>${interacts}</div></div>`;
    }).join('');
    if(UM.more) html+='<div class="lmbtn"><button id="load-more-um">加载更多</button></div>';
    box.innerHTML=headHtml+html;
}
window.deleteUMoment=async function(mid){

  if(!confirm('确定删除这条动态吗？'))return;
  var d=await call('/api/moments/'+mid,'DELETE');
  if(!d.error){loadUserMoments(false);loadMoments();}
};
window.likeUMoment=async function(mid){
  var d=await call('/api/moments/'+mid+'/like','POST');
  if(!d.error){
    loadUserMoments(false);
    if(document.getElementById('pinned-moments-ov').classList.contains('on'))loadPinnedMoments();
  }
};
window.commentUMoment=function(mid){
  S_Moments._cmtMid=mid;S_Moments._cmtImgs=[];
  document.getElementById('cmt-input').value='';renderCmtImgs();
  openOv('cmt-ov');
  setTimeout(function(){document.getElementById('cmt-input').focus();},100);
};

/* ====== 置顶朋友圈 ====== */
window.togglePinMoment=async function(mid){
var d=await call('/api/moments/'+mid+'/pin','POST');
if(d.error){toast(d.error);return;}
toast(d.pinned?'已置顶':'已取消置顶');
loadUserMoments(false);
loadMoments();
if(document.getElementById('pinned-moments-ov').classList.contains('on'))loadPinnedMoments();
};
window.openPinnedMoments=function(){
document.getElementById('pinned-title').textContent=(UM.uid===S.user.id)?'📌 置顶的朋友圈':'📌 '+((S.pcUser&&S.pcUser.username)||'TA')+' 的置顶';
document.getElementById('pinned-moments-list').innerHTML='<div class="ldots"><span></span><span></span><span></span></div>';
openOv('pinned-moments-ov');
loadPinnedMoments();
};
async function loadPinnedMoments(){
var box=document.getElementById('pinned-moments-list');
var isMine=(UM.uid===S.user.id);
/* 服务端已支持 pinned=1 过滤，1 次请求替代原来的最多 20 次串行翻页请求 */
var d=await call('/api/moments?user_id='+UM.uid+'&pinned=1&page=1');
if(d.error){box.innerHTML='<div class="empty-s"><div class="ei">⚠️</div><p>'+esc(d.error)+'</p></div>';return;}
var all=Array.isArray(d)?d.filter(function(m){return m.pinned;}):[];
if(!all.length){box.innerHTML='<div class="empty-s"><div class="ei">📌</div><p>'+(isMine?'还没有置顶的动态<br>去「我的朋友圈」点「置顶」吧':'TA 还没有你可以查看的置顶动态')+'</p></div>';return;}
box.innerHTML=all.map(function(m){
var av=avS(m.user,'42px','42px','18px','8px');
var imgsHtml='';
if(m.images&&m.images.length>0){
    imgsHtml='<div style="display:flex;flex-wrap:wrap;gap:4px;margin-top:8px;">'+m.images.map(function(it){return momentImgHtml(it,80,80);}).join('')+'</div>';
}
var cmtsHtml=m.comments.map(c=>{
var delCmt=(c.user_id===S.user.id||m.user.id===S.user.id)?` <span style="color:#D32F2F;cursor:pointer;font-size:11px;margin-left:4px;" onclick="deleteMomentComment(${m.id}, ${c.id})">删除</span>`:'';
var imgHtml=momentCommentImgHtml(c.image);
return `<div class="moment-cmt"><span class="cname" style="cursor:pointer" onclick="showProfile(${c.user_id})">${esc(c.username)}</span>: ${esc(c.content)}${imgHtml}${delCmt}</div>`;
}).join('');
var likesHtml=m.likes.length>0?`<div class="moment-likes">♡ ${m.likes.map(esc).join(', ')}</div>`:'';
var interacts=(likesHtml||cmtsHtml)?`<div class="moment-interacts">${likesHtml}${cmtsHtml}</div>`:'';
var pinBtn=isMine?`<button class="moment-act-btn" style="color:#F59E0B" onclick="togglePinMoment(${m.id})">取消置顶</button>`:'';
return `<div class="moment-card"><div class="moment-av" style="${av.sty};cursor:pointer" onclick="showProfile(${m.user.id})">${av.em}</div><div class="moment-body"><div class="moment-name" style="cursor:pointer;display:inline-block;" onclick="showProfile(${m.user.id})">${esc(m.user.username)}</div><div class="moment-txt">${renderBubble(m.content)}</div>${imgsHtml}<div class="moment-time-row"><span>${fmtT(m.created_at)}</span><div class="moment-acts">${pinBtn}<button class="moment-act-btn" onclick="likeUMoment(${m.id})">点赞</button><button class="moment-act-btn" onclick="commentUMoment(${m.id})">评论</button></div></div>${interacts}</div></div>`;
}).join('');
}

/* ============================================================
   修改好友备注（支持 会话设置 & 通讯录列表 两个入口）
   ============================================================ */
(function () {

  /* 弹窗不存在时自动补建，防止 index.php 缺代码导致功能失效 */
  if (!document.getElementById('remark-ov')) {
    var ov = document.createElement('div');
    ov.className = 'ov';
    ov.id = 'remark-ov';
    ov.innerHTML =
      '<div class="modal">' +
        '<h3>✏️ 修改备注</h3>' +
        '<div class="fg"><input id="remark-input" type="text" maxlength="32" placeholder="输入备注名（留空则清除备注）"></div>' +
        '<div class="mfoot">' +
          '<button class="bcancel" id="remark-cancel">取消</button>' +
          '<button class="bsave" id="remark-save">保 存</button>' +
        '</div>' +
      '</div>';
    document.body.appendChild(ov);
  }

  var btn  = document.getElementById('cs-remark');
  var inp  = document.getElementById('remark-input');
  var cBtn = document.getElementById('remark-cancel');
  var sBtn = document.getElementById('remark-save');

  if (!inp || !cBtn || !sBtn) {
    console.warn('[备注] 缺少元素：', {
      输入框: !!inp,
      取消:   !!cBtn,
      保存:   !!sBtn
    });
    return;
  }

  /* 当前备注对象：优先通讯录列表指定的目标，其次当前会话 */
  function remarkTarget() {
    if (S._remarkTarget) {
      var f = (S.friends || []).find(function (x) { return x.id === S._remarkTarget; });
      if (f) return f;
    }
    if (S.cur && !S.isGroup) return S.cur;
    return null;
  }

  /* 入口一：会话设置 → 修改备注（沿用原有入口） */
  window.openRemark = function () {
    var t = remarkTarget();
    if (!t) return;
    inp.value = t.remark || '';
    openOv('remark-ov');
    setTimeout(function () { inp.focus(); }, 80);
  };

  /* 入口二：通讯录列表 → 更多 → 修改备注（传入好友ID） */
  window.openFriendRemark = function (fid) {
    S._remarkTarget = fid;
    openRemark();
  };

  if (btn) {
    btn.onclick = function () {
      S._remarkTarget = 0;
      openRemark();
    };
  }

  cBtn.onclick = function () {
    closeOv('remark-ov');
    S._remarkTarget = 0;
  };

  sBtn.onclick = async function () {
    var t = remarkTarget();
    if (!t) return;

    var r = inp.value.trim();

    sBtn.disabled = true;
    sBtn.textContent = '保存中…';

    var d = await call('/api/friends/' + t.id + '/remark', 'POST', { remark: r });

    sBtn.disabled = false;
    sBtn.textContent = '保 存';

    if (d.error) { toast(d.error); return; }

    /* 同步到内存中的数据，界面即时刷新 */
    t.remark = d.remark;
    S._remarkTarget = 0;

    var c = (S.chats || []).find(function (x) {
      return x.type === 'private' && x.id === t.id;
    });
    if (c) c.remark = d.remark;

    closeOv('remark-ov');

    /* 如果当前正在和该好友聊天，顶部名字也同步 */
    if (S.cur && S.cur.id === t.id && !S.isGroup) {
      var cn = document.getElementById('ch-name');
      if (cn) cn.textContent = dispName(S.cur);
    }

          CACHE.set('chats',S.chats);CACHE.set('friends',S.friends);
          renderChats();
      renderFriends();
      toast(d.remark ? ('备注已保存：' + d.remark + '（' + t.username + '）') : '备注已清除');
     };
    })();

    /* ============================================================
       全部初始化完成：打上"就绪"标记。
       index.php 末尾的看门狗据此判断 app.js 是否完整执行——
       如果脚本中途崩掉（典型表现：Via 等浏览器点登录没反应），
       看门狗会给出提示并尝试绕过缓存重新加载脚本自愈。
       ============================================================ */
    window.__APP_READY__ = true;

    (function registerAppSW(){
      if(!('serviceWorker' in navigator))return;
      var go=function(){
        setTimeout(function(){
          navigator.serviceWorker.register('/sw.js',{updateViaCache:'none'}).catch(function(){});
        },500);
      };
      if(document.readyState==='complete')go();
      else window.addEventListener('load',go);
    })();

/* ============================================================
【ILYK_QR_V4 补丁④】扫码 / 我的二维码 自愈版（追加在文件末尾）
解决：CDN 库加载失败导致"摄像头不弹权限框""二维码组件加载失败"
- 弹窗缺失时动态创建，不再依赖 index.php 是否打入弹窗代码
- 两个库改为 4 个 CDN 依次回退（jsdelivr 国内不稳，自动切 bootcdn 等源）
- 重新声明 openScan / openMyQr 覆盖旧版（后声明的同名函数优先生效）
============================================================ */
function _ilykLoadLib(urls,ok,fail){
  var i=0;
  (function next(){
    if(i>=urls.length){if(fail)fail();return;}
    var s=document.createElement('script');
    var done=false;
    var timer=setTimeout(function(){
      if(done)return;done=true;
      try{s.remove();}catch(e){}
      next();
    },6000);
    s.src=urls[i++];
    s.onload=function(){if(done)return;done=true;clearTimeout(timer);ok();};
    s.onerror=function(){if(done)return;done=true;clearTimeout(timer);try{s.remove();}catch(e){}next();};
    document.head.appendChild(s);
  })();
}
var _QR_LIB=[
  'https://cdn.jsdelivr.net/npm/qrcode-generator@1.4.4/qrcode.js',
  'https://unpkg.com/qrcode-generator@1.4.4/qrcode.js',
  'https://cdnjs.cloudflare.com/ajax/libs/qrcode-generator/1.4.4/qrcode.js',
  'https://cdn.bootcdn.net/ajax/libs/qrcode-generator/1.4.4/qrcode.js'
];
var _SCAN_LIB=[
  'https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js',
  'https://cdn.jsdelivr.net/npm/html5-qrcode@2.3.8/html5-qrcode.min.js',
  'https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js',
  'https://cdn.bootcdn.net/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js'
];
function _ilykEnsureModals(){
  if(!document.getElementById('scan-ov')){
    var s=document.createElement('div');
    s.className='ov';s.id='scan-ov';
    s.innerHTML='<div class="modal" style="width:min(92vw,360px)">'
      +'<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px">'
      +'<h3 style="margin:0;font-size:16px">📷 扫一扫</h3>'
      +'<button id="scan-close-btn" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2,#6B7280);line-height:1">✕</button></div>'
      +'<div id="scan-reader" style="width:100%;border-radius:12px;overflow:hidden;background:#0E1117;min-height:230px"></div>'
      +'<div id="scan-tip" style="text-align:center;font-size:12.5px;color:var(--txt2,#6B7280);margin-top:10px;line-height:1.6">正在加载扫码组件…</div>'
      +'</div>';
    document.body.appendChild(s);
  }
  if(!document.getElementById('myqr-ov')){
    var m=document.createElement('div');
    m.className='ov';m.id='myqr-ov';
    m.innerHTML='<div class="modal" style="width:min(92vw,360px);text-align:center">'
      +'<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">'
      +'<h3 style="margin:0;font-size:16px">🎴 我的二维码</h3>'
      +'<button onclick="closeOv(\'myqr-ov\')" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2,#6B7280);line-height:1">✕</button></div>'
      +'<div id="myqr-box" style="margin:4px auto 12px;padding:12px;background:#fff;border:1.5px solid var(--border,#E5E7EB);border-radius:14px;display:flex;align-items:center;justify-content:center;width:236px;min-height:236px"></div>'
      +'<div id="myqr-name" style="font-size:16px;font-weight:800;color:var(--txt,#0A0D14)"></div>'
      +'<div id="myqr-id" style="font-size:12.5px;color:var(--txt2,#6B7280);margin-top:3px"></div>'
      +'<div style="font-size:11.5px;color:var(--txt3,#9CA3AF);margin-top:10px;line-height:1.6">'+esc((window.__SITE_CONFIG__&&window.__SITE_CONFIG__.brand&&window.__SITE_CONFIG__.brand.name)||'iLykChat')+' 用户扫码可直接添加你为好友<br>微信等外部扫码会打开你的名片链接</div>'
      +'<div class="mfoot"><button class="bsave" onclick="closeOv(\'myqr-ov\')">完 成</button></div>'
      +'</div>';
    document.body.appendChild(m);
  }
  /* 动态创建（或此前未绑定）的关闭按钮：绑一次停止摄像头+关弹窗 */
  var cb=document.getElementById('scan-close-btn');
  if(cb)cb.onclick=function(){stopScan();closeOv('scan-ov');};
  var ov=document.getElementById('scan-ov');
  if(ov)ov.onclick=function(e){if(e.target===ov){stopScan();closeOv('scan-ov');}};
}
/* ===== 覆盖版：扫一扫 ===== */
function openScan(){
  _ilykEnsureModals();
  openOv('scan-ov');
  _scanDone=false;
  var tip=document.getElementById('scan-tip');
  if(!tip)return;
  function begin(){
    var ov=document.getElementById('scan-ov');
    if(!ov||!ov.classList.contains('on'))return;
    tip.textContent='正在请求摄像头权限…（若无弹窗请检查浏览器地址栏的权限图标）';
    startScan(tip);
  }
  tip.textContent='正在加载扫码组件…';
  if(window.Html5Qrcode){begin();return;}
  _ilykLoadLib(_SCAN_LIB,begin,function(){
    tip.innerHTML='扫码组件加载失败（所有 CDN 均不可达）。<br>请检查网络或更换网络环境后重试。';
  });
}
/* ===== 覆盖版：我的二维码 ===== */
function openMyQr(){
  var u=S.user;
  if(!u){toast('请先登录');return;}
  _ilykEnsureModals();
  var box=document.getElementById('myqr-box');
  if(!box)return;
  document.getElementById('myqr-name').textContent=u.username||'';
  document.getElementById('myqr-id').textContent='@'+(u.account_id||'');
  openOv('myqr-ov');
  var text=siteBase()+'qr.php?id='+encodeURIComponent(u.account_id||'');
  function draw(){
    try{
      var qr=qrcode(0,'M');qr.addData(text);qr.make();
      box.innerHTML=qr.createSvgTag({cellSize:5,margin:2,scalable:true});
    }catch(e){
      box.innerHTML='<div style="font-size:12px;color:#9CA3AF">二维码生成失败</div>';
    }
  }
  if(window.qrcode){draw();return;}
  box.innerHTML='<div style="font-size:12.5px;color:#6B7280;padding:20px 0">二维码组件加载中…</div>';
  _ilykLoadLib(_QR_LIB,draw,function(){
    box.innerHTML='<div style="font-size:12.5px;color:#9CA3AF;padding:20px 0">组件加载失败（所有 CDN 均不可达）<br>请检查网络后重试</div>';
  });
}

/* ============================================================
   群二维码：会话设置 → 群二维码
   二维码内容：{站点}qr.php?gid=<群ID>
   - 已登录用户在 app 内扫一扫扫码：handleScanResult 识别 gid → 调 /api/groups/join 直接入群
   - 未登录/外部扫码落在 qr.php 页面（如需支持请额外扩展 qr.php 处理 gid 参数）
   ============================================================ */
function openGroupQr(){
  if(!S.cur||!S.isGroup){toast('请先进入群聊');return;}
  var gid=S.cur.group_id;
  if(!gid){toast('群信息缺失，请刷新后重试');return;}
  /* 若 index.php 未注入 gqr-ov 弹窗，这里兜底动态创建 */
  if(!document.getElementById('gqr-ov')){
    var d=document.createElement('div');
    d.className='ov';d.id='gqr-ov';
    d.innerHTML='<div class="modal" style="width:min(92vw,360px);text-align:center">'
      +'<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px">'
      +'<h3 style="margin:0;font-size:16px">🎴 群二维码</h3>'
      +'<button onclick="closeOv(\'gqr-ov\')" style="background:none;border:none;font-size:20px;cursor:pointer;color:var(--txt2,#6B7280);line-height:1">✕</button></div>'
      +'<div id="gqr-box" style="margin:4px auto 12px;padding:12px;background:#fff;border:1.5px solid var(--border,#E5E7EB);border-radius:14px;display:flex;align-items:center;justify-content:center;width:236px;min-height:236px"></div>'
      +'<div id="gqr-name" style="font-size:16px;font-weight:800;color:var(--txt,#0A0D14)"></div>'
      +'<div id="gqr-gid" style="font-size:12.5px;color:var(--txt2,#6B7280);margin-top:3px"></div>'
      +'<div style="font-size:14px;color:var(--g,#07C160);font-weight:700;margin-top:16px;padding-top:12px;border-top:1px dashed var(--border,#E5E7EB);line-height:1.6">邀请好友扫码入群</div>'
      +'<div class="mfoot"><button class="bsave" onclick="closeOv(\'gqr-ov\')">完 成</button></div>'
      +'</div>';
    document.body.appendChild(d);
  }
  var box=document.getElementById('gqr-box');
  if(!box)return;
  document.getElementById('gqr-name').textContent=S.cur.username||'群聊';
  document.getElementById('gqr-gid').textContent='群ID：'+gid;
  box.innerHTML='<div style="font-size:12.5px;color:#6B7280;padding:20px 0">二维码生成中…</div>';
  openOv('gqr-ov');
  var text=siteBase()+'qr.php?gid='+encodeURIComponent(gid);
  function draw(){
    try{
      var qr=qrcode(0,'M');qr.addData(text);qr.make();
      box.innerHTML=qr.createSvgTag({cellSize:5,margin:2,scalable:true});
    }catch(e){
      box.innerHTML='<div style="font-size:12px;color:#9CA3AF">二维码生成失败</div>';
    }
  }
  if(window.qrcode){draw();return;}
  box.innerHTML='<div style="font-size:12.5px;color:#6B7280;padding:20px 0">二维码组件加载中…</div>';
  _ilykLoadLib(_QR_LIB,draw,function(){
    box.innerHTML='<div style="font-size:12.5px;color:#9CA3AF;padding:20px 0">组件加载失败<br>请检查网络后重试</div>';
  });
}
