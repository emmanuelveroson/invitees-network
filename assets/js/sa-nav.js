/* Shared Super Admin sidebar markup */
(function () {
  const groups = [
    {
      label: "NETWORK",
      items: [
        { href: "super-admin.html", icon: "layout-dashboard", label: "Dashboard" },
        { href: "tenants.html", icon: "building-2", label: "Tenants" },
        { href: "sites.html", icon: "map-pin", label: "Locations" },
        { href: "agents.html", icon: "users", label: "Agents / Resellers" },
        { href: "router-health.html", icon: "router", label: "Routers & Health" },
        { href: "support.html", icon: "life-buoy", label: "Support Tickets" },
        { href: "system-settings.html", icon: "settings", label: "System Settings" },
        { href: "portal-settings.html", icon: "megaphone", label: "Portal & Promos" },
        { href: "audit-logs.html", icon: "scroll-text", label: "Audit Logs" },
      ],
    },
    {
      label: "FINANCE",
      items: [
        { href: "payment-settings.html", icon: "credit-card", label: "Payment Gateways" },
        { href: "wallet.html", icon: "wallet", label: "Wallet & Payouts" },
        { href: "commission-rules.html", icon: "percent", label: "Commission Rules" },
        { href: "reports.html", icon: "bar-chart-3", label: "Reports" },
      ],
    },
  ];

  function currentFile() {
    const parts = location.pathname.split("/");
    return parts[parts.length - 1] || "super-admin.html";
  }

  window.inviteesSaNav = function (active) {
    const file = active || currentFile();
    return groups
      .map((group) => {
        const links = group.items
          .map((item) => {
            const on = item.href === file ? " active" : "";
            return `<a class="nav-item${on}" href="${item.href}"><i data-lucide="${item.icon}"></i>${item.label}</a>`;
          })
          .join("");
        return `<div class="nav-group-label">${group.label}</div>${links}`;
      })
      .join("");
  };

  window.inviteesSaMountNav = function (active) {
    const host = document.querySelector("[data-sa-nav]");
    if (!host) return;
    host.innerHTML = window.inviteesSaNav(active);
    if (window.lucide) lucide.createIcons();
    if (typeof window.inviteesShellMobileRefresh === "function") {
      window.inviteesShellMobileRefresh();
    }
  };
})();
