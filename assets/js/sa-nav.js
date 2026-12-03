/* Shared Super Admin sidebar markup */
(function () {
  const items = [
    { href: "super-admin.html", icon: "layout-dashboard", label: "Dashboard" },
    { href: "tenants.html", icon: "building-2", label: "Tenants" },
    { href: "agents.html", icon: "users", label: "Agents / Resellers" },
    { href: "router-health.html", icon: "router", label: "Routers & Health" },
    { href: "payment-settings.html", icon: "credit-card", label: "Payment Gateways" },
    { href: "wallet.html", icon: "wallet", label: "Wallet & Payouts" },
    { href: "commission-rules.html", icon: "percent", label: "Commission Rules" },
    { href: "reports.html", icon: "bar-chart-3", label: "Reports" },
    { href: "support.html", icon: "life-buoy", label: "Support Tickets" },
    { href: "system-settings.html", icon: "settings", label: "System Settings" },
  ];

  function currentFile() {
    const parts = location.pathname.split("/");
    return parts[parts.length - 1] || "super-admin.html";
  }

  window.inviteesSaNav = function (active) {
    const file = active || currentFile();
    return items
      .map((item) => {
        const on = item.href === file ? " active" : "";
        return `<a class="nav-item${on}" href="${item.href}"><i data-lucide="${item.icon}"></i>${item.label}</a>`;
      })
      .join("");
  };

  window.inviteesSaMountNav = function (active) {
    const host = document.querySelector("[data-sa-nav]");
    if (!host) return;
    host.innerHTML = window.inviteesSaNav(active);
    if (window.lucide) lucide.createIcons();
  };
})();
