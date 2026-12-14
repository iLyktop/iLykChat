self.addEventListener('push', function(event) {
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

self.addEventListener('notificationclick', function(event) {
  event.notification.close();
  event.waitUntil(
    clients.matchAll({ type: 'window' }).then(windowClients => {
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
