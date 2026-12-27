/* Dedicated office scope. No fetch handler and no Cache Storage. */
self.addEventListener('push', event => {
    let payload;
    try { payload = event.data?.json(); } catch (_) { return; }
    if (payload?.v !== 1 || typeof payload.action !== 'string' || !/^[A-Za-z0-9+/=_-]{1,2048}$/.test(payload.action)) return;
    event.waitUntil(self.registration.showNotification('Светофор мебели', {
        body: 'Есть новое служебное уведомление. Откройте админку.',
        data: { action: payload.action },
    }));
});
self.addEventListener('notificationclick', event => {
    event.notification.close();
    const action = event.notification.data?.action;
    if (typeof action !== 'string' || !/^[A-Za-z0-9+/=_-]{1,2048}$/.test(action)) return;
    const url = new URL('/office/staff-notification-preferences', self.location.origin);
    url.hash = 'staff-push=' + encodeURIComponent(action);
    event.waitUntil(self.clients.openWindow(url.href));
});
self.addEventListener('pushsubscriptionchange', event => {
    // Renewal always requires explicit consent from an authenticated staff session.
    if (event.newSubscription) event.waitUntil(event.newSubscription.unsubscribe());
});
