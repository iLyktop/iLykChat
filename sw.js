/* ============================================================
   sw.js — iLykChat Service Worker（App Shell 秒开缓存 + 静态资源缓存 + Web Push 推送）
   ============================================================ */
var SHELL_CACHE = 'ilykchat-shell-v1';
var STATIC_CACHE = 'ilykchat-static-v1';
var SHELL_KEY = '/__app_shell__';
var PRECACHE_URLS = ['/logo.jpeg', '/favicon.ico'];
var BYPASS_RE = /^\/(api|sse|ai_chat|ai_clear|notice|captcha|bing|qr|admin|install|push_fix|push_guide|sync_ping|upload_serve|manifest)(\.php|\/|$)/i;
var BYPASS_PREFIXES = ['/download/', '/data/', '/includes/', '/defaults/'];
var ASSET_TAG_RE = /(?:style|app|notice_popup)(?:\.min)?\.(?:css|js)\?v=\d+/g;

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(STATIC_CACHE)
      .then(function (cache) { return cache.addAll(PRECACHE_URLS); })
      .catch(function () {})
      .then(function () { return self.skipWaiting(); })
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(
        keys.map(function (k) {
          if (k.indexOf('ilykchat-') === 0 && k !== SHELL_CACHE && k !== STATIC_CACHE) {
            return caches.delete(k);
          }
        })
      );
    }).then(function () { return self.clients.claim(); })
  );
});

function shouldBypass(url) {
  var p = url.pathname;
  if (p === '/sw.js') return true;
  if (url.search.indexOf('_nocache=') !== -1) return true;
  if (BYPASS_RE.test(p)) return true;
  for (var i = 0; i < BYPASS_PREFIXES.length; i++) {
    if (p.indexOf(BYPASS_PREFIXES[i]) === 0) return true;
  }
  return false;
}

function extractAssetUrls(html) {
  var found = html ? (html.match(ASSET_TAG_RE) || []) : [];
  var seen = {};
  var out = [];
  for (var i = 0; i < found.length; i++) {
    var u = '/' + found[i];
    if (!seen[u]) { seen[u] = 1; out.push(u); }
  }
  return out;
}

function pruneOldVersions(cache, targetUrl) {
  var tUrl;
  try { tUrl = new URL(targetUrl); } catch (e) { return Promise.resolve(); }
  return cache.keys().then(function (keys) {
    return Promise.all(keys.map(function (req) {
      try {
        var rUrl = new URL(req.url);
        if (rUrl.pathname === tUrl.pathname && rUrl.search !== tUrl.search) {
          return cache.delete(req);
        }
      } catch (e) {}
    }));
  }).catch(function () {});
}

function warmAssets(oldHtml, newHtml) {
  var oldSet = {};
  extractAssetUrls(oldHtml).forEach(function (u) { oldSet[u] = 1; });
  var freshList = extractAssetUrls(newHtml);
  if (!freshList.length) return Promise.resolve();
  return caches.open(STATIC_CACHE).then(function (cache) {
    return Promise.all(freshList.map(function (u) {
      return cache.match(u).then(function (hit) {
        if (hit && oldSet[u]) return;
        if (hit) return;
        return fetch(u, { credentials: 'same-origin' }).then(function (resp) {
          if (resp && resp.ok && !resp.redirected) {
            return cache.put(u, resp.clone()).then(function () {
              return pruneOldVersions(cache, new URL(u, self.location.origin).href);
            });
          }
        }).catch(function () {});
      });
    }));
  }).catch(function () {});
}

function handleShell(req, event) {
  var shellReq = new Request(SHELL_KEY);
  return caches.open(SHELL_CACHE).then(function (cache) {
    return cache.match(shellReq).then(function (cached) {
      var revalidate = function () {
        var oldHtmlPromise = cached ? cached.clone().text().catch(function () { return ''; }) : Promise.resolve('');
        return fetch(req.url, { cache: 'no-store', credentials: 'same-origin' }).then(function (resp) {
          var ct = (resp.headers && resp.headers.get('content-type')) || '';
          if (resp && resp.ok && !resp.redirected && ct.indexOf('text/html') !== -1) {
            var forCheck = resp.clone();
            var forStore = resp.clone();
            var update = forCheck.text().then(function (newHtml) {
              if (newHtml.indexOf('id="app"') === -1) return;
              return cache.put(shellReq, forStore).then(function () {
                return oldHtmlPromise.then(function (oldHtml) {
                  return warmAssets(oldHtml, newHtml);
                });
              });
            }).catch(function () {});
            if (event && event.waitUntil) event.waitUntil(update);
          }
          return resp;
        }).catch(function (err) {
          if (cached) return cached;
          throw err;
        });
      };

      if (cached) {
        var bg = revalidate().catch(function () {});
        if (event && event.waitUntil) event.waitUntil(bg);
        return cached;
      }
      return revalidate();
    });
  });
}

function handleVersionedAsset(req, event) {
  return caches.open(STATIC_CACHE).then(function (cache) {
    return cache.match(req).then(function (hit) {
      if (hit) return hit;
      return fetch(req).then(function (resp) {
        if (resp && resp.ok && !resp.redirected) {
          var store = cache.put(req, resp.clone()).then(function () {
            return pruneOldVersions(cache, req.url);
          }).catch(function () {});
          if (event && event.waitUntil) event.waitUntil(store);
        }
        return resp;
      });
    });
  });
}

function handleMediaAsset(req, event) {
  return caches.open(STATIC_CACHE).then(function (cache) {
    return cache.match(req).then(function (cached) {
      var net = fetch(req).then(function (resp) {
        if (resp && resp.ok && !resp.redirected) {
          var put = cache.put(req, resp.clone()).catch(function () {});
          if (event && event.waitUntil) event.waitUntil(put);
        }
        return resp;
      }).catch(function (err) {
        if (cached) return cached;
        throw err;
      });
      if (cached) {
        if (event && event.waitUntil) event.waitUntil(net.catch(function () {}));
        return cached;
      }
      return net;
    });
  });
}

self.addEventListener('fetch', function (event) {
  var req = event.request;
  if (req.method !== 'GET') return;
  var url;
  try { url = new URL(req.url); } catch (e) { return; }
  if (url.origin !== self.location.origin) return;
  if (shouldBypass(url)) return;

  var p = url.pathname;
  if (req.mode === 'navigate' && (p === '/' || p === '/index.php')) {
    event.respondWith(handleShell(req, event));
    return;
  }
  if (/\.(?:css|js)$/i.test(p) && /[?&]v=/.test(url.search)) {
    event.respondWith(handleVersionedAsset(req, event));
    return;
  }
  if (/\.(?:jpe?g|png|webp|ico|svg|woff2)$/i.test(p)) {
    event.respondWith(handleMediaAsset(req, event));
  }
});

self.addEventListener('push', function (event) {
  if (event.data) {
    try {
      const data = event.data.json();
      const icon = data.icon || '/logo.jpeg';
      const options = {
        body: data.body || '你收到了一条消息',
        icon: icon,
        badge: icon,
        data: { url: data.url || '/' }
      };
      event.waitUntil(
        self.registration.showNotification(data.title || '新消息', options)
      );
    } catch (e) {
      event.waitUntil(
        self.registration.showNotification('新消息', {
          body: event.data.text(),
          icon: '/logo.jpeg'
        })
      );
    }
  }
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  event.waitUntil(
    clients.matchAll({ type: 'window' }).then(function (windowClients) {
      for (var i = 0; i < windowClients.length; i++) {
        var client = windowClients[i];
        if (client.url.indexOf(event.notification.data.url) !== -1 && 'focus' in client) {
          return client.focus();
        }
      }
      if (clients.openWindow) {
        return clients.openWindow(event.notification.data.url);
      }
    })
  );
});
