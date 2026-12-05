/* Live dashboard helpers - INVITEES NETWORK */
(function () {
  function money(n) {
    const v = Number(n) || 0;
    return "TZS " + v.toLocaleString("en-TZ", { maximumFractionDigits: 0 });
  }

  function setText(sel, value) {
    document.querySelectorAll(sel).forEach((el) => {
      el.textContent = value;
    });
  }

  function fillProfile(user) {
    if (!user) return;
    const name = user.full_name || user.name || "User";
    const initial = (name.trim()[0] || "U").toUpperCase();
    document.querySelectorAll(".profile-chip .who, .topbar h1 .uname").forEach((el) => {
      el.textContent = name.split(" ")[0];
    });
    document.querySelectorAll(".profile-chip .avatar").forEach((el) => {
      el.textContent = initial;
    });
    document.querySelectorAll(".profile-chip .role").forEach((el) => {
      const map = {
        bizowner: "Business Owner",
        superadmin: "Super Admin",
        reseller: "Reseller",
        manager: "Manager",
        installer: "Agent / Installer",
      };
      el.textContent = map[user.role] || user.role;
    });
    const greet = document.querySelector("[data-greet]");
    if (greet) greet.textContent = "Karibu, " + name.split(" ")[0];
  }

  async function loadDashboard(opts = {}) {
    if (!window.dimariaApi) throw new Error("API client missing");
    const res = await dimariaApi.get("/dashboard");
    const { user, stats } = res;
    fillProfile(user);

    setText("[data-stat=routers]", String(stats.routers || 0));
    setText("[data-stat=routers-online]", String(stats.routers_online || 0));
    setText("[data-stat=customers]", String(stats.customers || 0));
    setText("[data-stat=customers-active]", String(stats.customers_active || 0));
    setText("[data-stat=wallet]", money(stats.wallet_balance));
    setText("[data-stat=revenue]", money(stats.revenue_month));
    setText("[data-stat=vouchers]", String(stats.vouchers || 0));
    setText("[data-stat=vouchers-available]", String(stats.vouchers_available || 0));
    setText("[data-stat=vouchers-redeemed]", String(stats.vouchers_redeemed || 0));
    setText("[data-stat=tickets]", String(stats.tickets_open || 0));
    setText("[data-stat=tenants]", String(stats.tenants || 0));

    const empty = document.querySelector("[data-empty-state]");
    const live = document.querySelector("[data-live-panel]");
    const hasActivity =
      (stats.routers || 0) + (stats.customers || 0) + (stats.vouchers || 0) + (stats.tenants || 0) > 0;
    if (empty) empty.style.display = hasActivity ? "none" : "";
    if (live) live.style.display = hasActivity ? "" : "none";

    const pkgBox = document.querySelector("[data-packages]");
    if (pkgBox && Array.isArray(stats.packages)) {
      pkgBox.innerHTML =
        stats.packages
          .slice(0, 5)
          .map(
            (p, i) =>
              `<div class="list-row"><div class="rank">${i + 1}</div><div class="name">${escapeHtml(
                p.name
              )}</div><div class="val">${money(p.price_tzs)}</div></div>`
          )
          .join("") || '<div class="hint">Hakuna packages bado.</div>';
    }

    const routerBox = document.querySelector("[data-routers]");
    if (routerBox && Array.isArray(stats.routers_list)) {
      routerBox.innerHTML =
        stats.routers_list
          .slice(0, 8)
          .map((r) => {
            const ok = r.status === "online";
            return `<div class="list-row"><div class="rank"><i data-lucide="router" style="width:12px;height:12px"></i></div><div class="name">${escapeHtml(
              r.name
            )}<div class="meta">${r.live_sessions || 0} sessions · ${r.bandwidth_mbps || 0} Mbps</div></div><span class="badge ${
              ok ? "ok" : "bad"
            }">${ok ? "Online" : escapeHtml(r.status || "offline")}</span></div>`;
          })
          .join("") || '<div class="hint">Hakuna routers bado.</div>';
    }

    const payBox = document.querySelector("[data-payments]");
    if (payBox && Array.isArray(stats.recent_payments)) {
      payBox.innerHTML =
        stats.recent_payments
          .map(
            (p) =>
              `<div class="list-row"><div class="rank"><i data-lucide="banknote" style="width:12px;height:12px"></i></div><div class="name">${money(
                p.amount_tzs
              )}<div class="meta">${escapeHtml(
                p.gateway ? "Mobile money" : "—"
              )} · ${escapeHtml(
                p.status || ""
              )}</div></div><div class="meta">${escapeHtml(
                (p.created_at || "").slice(0, 16)
              )}</div></div>`
          )
          .join("") || '<div class="hint">Hakuna malipo bado.</div>';
    }

    if (window.lucide) lucide.createIcons();
    if (typeof opts.onLoaded === "function") opts.onLoaded({ user, stats });
    return { user, stats };
  }

  function escapeHtml(s) {
    return String(s || "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  window.inviteesMoney = money;
  window.inviteesLoadDashboard = loadDashboard;
  window.inviteesFillProfile = fillProfile;
})();
