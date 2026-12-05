/* Shared Business Owner sidebar markup */
(function () {
  const groups = [
    {
      label: "NETWORK",
      items: [
        { href: "agent-admin.html", icon: "layout-dashboard", label: "Dashboard" },
        { href: "sites.html", icon: "map-pin", label: "Locations" },
        { href: "router-health.html", icon: "router", label: "Routers & Health" },
        { href: "sessions.html", icon: "activity", label: "Live Sessions" },
        { href: "customers.html", icon: "users", label: "Customers" },
        { href: "orders.html", icon: "receipt", label: "Orders" },
        { href: "packages-manage.html", icon: "boxes", label: "Packages" },
        { href: "vouchers.html", icon: "ticket", label: "Vouchers" },
        { href: "sellers.html", icon: "handshake", label: "Sellers" },
        { href: "portal-settings.html", icon: "megaphone", label: "Portal & Promos" },
        { href: "portal.html", icon: "monitor-smartphone", label: "Captive Portal" },
      ],
    },
    {
      label: "FINANCE",
      items: [
        { href: "payment-settings.html", icon: "credit-card", label: "Payments" },
        { href: "wallet.html", icon: "wallet", label: "Wallet" },
        { href: "manager.html", icon: "user-cog", label: "Staff" },
        { href: "support.html", icon: "life-buoy", label: "Support" },
      ],
    },
  ];

  function currentFile() {
    const parts = location.pathname.split("/");
    return parts[parts.length - 1] || "agent-admin.html";
  }

  window.inviteesOwnerNav = function (active) {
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

  window.inviteesOwnerMountNav = function (active) {
    const host = document.querySelector("[data-owner-nav], [data-role-nav]");
    if (!host) return;
    host.innerHTML = window.inviteesOwnerNav(active);
    if (window.lucide) lucide.createIcons();
  };
})();
