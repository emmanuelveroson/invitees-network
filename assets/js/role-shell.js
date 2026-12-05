/* Mount role-aware sidebar + workspace chip for ops pages */
(function () {
  function currentFile() {
    const parts = location.pathname.split("/");
    return parts[parts.length - 1] || "";
  }

  function roleFromSession() {
    try {
      if (typeof window.dimariaGuard === "function" && window.__inviteesUser) {
        return window.__inviteesUser.role || "";
      }
    } catch (_e) {}
    try {
      const raw = localStorage.getItem("dimaria_session")
        || localStorage.getItem("invitees_user")
        || localStorage.getItem("dimaria_user");
      if (raw) return JSON.parse(raw).role || "";
    } catch (_e) {}
    return "";
  }

  function renderGroups(groups, active) {
    return groups
      .map((group) => {
        const links = group.items
          .map((item) => {
            const on = item.href === active ? " active" : "";
            return `<a class="nav-item${on}" href="${item.href}"><i data-lucide="${item.icon}"></i>${item.label}</a>`;
          })
          .join("");
        return `<div class="nav-group-label">${group.label}</div>${links}`;
      })
      .join("");
  }

  const managerNav = [
    { label: "NETWORK", items: [
      { href: "manager.html", icon: "layout-dashboard", label: "Dashboard" },
      { href: "packages-manage.html", icon: "boxes", label: "Packages" },
      { href: "vouchers.html", icon: "ticket", label: "Vouchers" },
      { href: "portal-settings.html", icon: "megaphone", label: "Portal & Promos" },
      { href: "router-health.html", icon: "router", label: "Routers" },
      { href: "support.html", icon: "life-buoy", label: "Support" },
    ]},
  ];

  const resellerNav = [
    { label: "NETWORK", items: [
      { href: "reseller.html", icon: "layout-dashboard", label: "Dashboard" },
      { href: "vouchers.html", icon: "ticket", label: "Vouchers" },
      { href: "portal.html", icon: "monitor-smartphone", label: "Sell Portal" },
    ]},
    { label: "FINANCE", items: [
      { href: "support.html", icon: "life-buoy", label: "Support" },
    ]},
  ];

  const installerNav = [
    { label: "NETWORK", items: [
      { href: "agent-installer.html", icon: "layout-dashboard", label: "Dashboard" },
      { href: "router-health.html", icon: "router", label: "Help onboard router" },
      { href: "support.html", icon: "life-buoy", label: "Support" },
    ]},
  ];

  window.inviteesMountRoleShell = function (opts) {
    opts = opts || {};
    const active = opts.active || currentFile();
    let role = opts.role || roleFromSession();
    document.body.classList.add("ops-body");

    // Prefer explicit host attributes
    const saHost = document.querySelector("[data-sa-nav]");
    const ownerHost = document.querySelector("[data-owner-nav]");
    const roleHost = document.querySelector("[data-role-nav]");

    if (saHost && window.inviteesSaNav && (role === "superadmin" || opts.forceSa || (!role && saHost))) {
      saHost.innerHTML = window.inviteesSaNav(active);
    } else if (ownerHost && window.inviteesOwnerNav) {
      ownerHost.innerHTML = window.inviteesOwnerNav(active);
    } else if (roleHost) {
      if (role === "superadmin" && window.inviteesSaNav) {
        roleHost.innerHTML = window.inviteesSaNav(active);
      } else if (role === "manager") {
        roleHost.innerHTML = renderGroups(managerNav, active);
      } else if (role === "reseller") {
        roleHost.innerHTML = renderGroups(resellerNav, active);
      } else if (role === "installer") {
        roleHost.innerHTML = renderGroups(installerNav, active);
      } else if (window.inviteesOwnerNav) {
        roleHost.innerHTML = window.inviteesOwnerNav(active);
      }
    }

    const chip = document.querySelector("[data-workspace-chip] .ws-title");
    if (chip && opts.workspace) chip.textContent = opts.workspace;

    const label = document.getElementById("consoleLabel");
    if (label) {
      if (role === "superadmin") label.textContent = "Super Admin";
      else if (role === "bizowner") label.textContent = "Business Owner Console";
      else if (role === "manager") label.textContent = "Manager Console";
      else if (role === "reseller") label.textContent = "Reseller";
      else if (role === "installer") label.textContent = "Agent Console";
    }

    if (window.lucide) lucide.createIcons();
    document.body.classList.add("inv-dash-ready");
    if (typeof window.inviteesShellMobileRefresh === "function") {
      window.inviteesShellMobileRefresh();
    }
    if (typeof window.inviteesMotionInit === "function") {
      window.inviteesMotionInit(document);
    }
    // Browser notification helper (idempotent)
    if (!document.querySelector('script[data-invitees-push]')) {
      var s = document.createElement("script");
      s.src = (window.INVITEES_BASE || "") + "/assets/js/invitees-push.js?v=20261205fix";
      s.defer = true;
      s.setAttribute("data-invitees-push", "1");
      document.head.appendChild(s);
    }
  };

  // Capture user from guard if pages set it
  const _guard = window.dimariaGuard;
  if (typeof _guard === "function") {
    window.dimariaGuard = function () {
      const u = _guard.apply(this, arguments);
      if (u) window.__inviteesUser = u;
      return u;
    };
  }
})();
