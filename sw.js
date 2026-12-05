/* INVITEES NETWORK service worker — dashboard notification helper */
self.addEventListener("install", function (event) {
  self.skipWaiting();
});

self.addEventListener("activate", function (event) {
  event.waitUntil(self.clients.claim());
});

self.addEventListener("notificationclick", function (event) {
  event.notification.close();
  event.waitUntil(
    self.clients.matchAll({ type: "window", includeUncontrolled: true }).then(function (clientsArr) {
      for (var i = 0; i < clientsArr.length; i++) {
        var c = clientsArr[i];
        if ("focus" in c) return c.focus();
      }
      if (self.clients.openWindow) return self.clients.openWindow("./");
    })
  );
});

self.addEventListener("message", function (event) {
  var data = event.data || {};
  if (data.type === "notify" && self.registration && self.registration.showNotification) {
    self.registration.showNotification(data.title || "INVITEES NETWORK", {
      body: data.body || "",
      icon: data.icon || "./assets/brand/invitees-network-logo.png",
      tag: data.tag || "invitees-alert",
    });
  }
});
