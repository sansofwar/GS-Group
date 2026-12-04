// Service Worker — GS Group (notificações nativas no computador)
self.addEventListener('install', function () {
    self.skipWaiting();
});

self.addEventListener('activate', function (e) {
    e.waitUntil(self.clients.claim());
});

// Ao clicar na notificação do computador, foca a aba aberta ou abre o destino
self.addEventListener('notificationclick', function (e) {
    e.notification.close();
    var destino = (e.notification.data && e.notification.data.url) || '/lembretes.php';

    e.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (janelas) {
            for (var i = 0; i < janelas.length; i++) {
                var j = janelas[i];
                if ('focus' in j) {
                    j.navigate(destino);
                    return j.focus();
                }
            }
            if (self.clients.openWindow) {
                return self.clients.openWindow(destino);
            }
        })
    );
});
