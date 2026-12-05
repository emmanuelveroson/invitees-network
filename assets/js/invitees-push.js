/* Browser notifications for INVITEES dashboards (permission + poll unread) */
(function () {
  if (window.__inviteesPushBooted) return;
  window.__inviteesPushBooted = true;

  var LAST_SEEN_KEY = "invitees_notif_seen_id";
  var pollMs = 45000;

  function api() {
    return window.dimariaApi || window.inviteesApi;
  }

  function canNotify() {
    return typeof Notification !== "undefined";
  }

  async function ensurePermission() {
    if (!canNotify()) return false;
    if (Notification.permission === "granted") return true;
    if (Notification.permission === "denied") return false;
    try {
      var p = await Notification.requestPermission();
      return p === "granted";
    } catch (_e) {
      return false;
    }
  }

  function showLocal(title, body) {
    if (!canNotify() || Notification.permission !== "granted") return;
    try {
      var n = new Notification(title || "INVITEES NETWORK", {
        body: body || "",
        icon: (window.INVITEES_BASE || "") + "/assets/brand/invitees-network-logo.png",
        tag: "invitees-" + String(title || "alert").slice(0, 40),
      });
      n.onclick = function () {
        window.focus();
        n.close();
      };
    } catch (_e) {}
  }

  async function registerSw() {
    if (!("serviceWorker" in navigator)) return null;
    try {
      var base = window.INVITEES_BASE || "";
      var reg = await navigator.serviceWorker.register(base + "/sw.js", { scope: base + "/" });
      return reg;
    } catch (_e) {
      return null;
    }
  }

  async function poll() {
    var client = api();
    if (!client || typeof client.get !== "function") return;
    try {
      var res = await client.get("/notifications?limit=10");
      var rows = res.notifications || [];
      if (!rows.length) return;
      var lastSeen = Number(localStorage.getItem(LAST_SEEN_KEY) || 0);
      var newest = lastSeen;
      rows
        .slice()
        .reverse()
        .forEach(function (row) {
          var id = Number(row.id || 0);
          if (id > lastSeen && Number(row.is_read || 0) === 0) {
            showLocal(row.title || "INVITEES NETWORK", row.body || "");
          }
          if (id > newest) newest = id;
        });
      if (newest > lastSeen) localStorage.setItem(LAST_SEEN_KEY, String(newest));
    } catch (_e) {
      // not logged in / endpoint unavailable
    }
  }

  async function boot() {
    await registerSw();
    var ok = await ensurePermission();
    if (!ok) return;
    poll();
    setInterval(poll, pollMs);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
  } else {
    boot();
  }

  window.inviteesNotify = showLocal;
})();
