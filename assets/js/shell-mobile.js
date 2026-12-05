/* Mobile sidebar drawer for INVITEES NETWORK dashboards */
(function () {
  var bound = false;

  function ensureBackdrop() {
    var backdrop = document.querySelector(".sidebar-backdrop");
    if (!backdrop) {
      backdrop = document.createElement("div");
      backdrop.className = "sidebar-backdrop";
      backdrop.setAttribute("data-sidebar-close", "");
      var shell = document.querySelector(".shell");
      if (shell) shell.insertBefore(backdrop, shell.firstChild);
      else document.body.prepend(backdrop);
    } else if (!backdrop.hasAttribute("data-sidebar-close")) {
      backdrop.setAttribute("data-sidebar-close", "");
    }
    return backdrop;
  }

  function ensureToggle() {
    var topbar = document.querySelector(".topbar");
    if (!topbar) return null;
    var btn = topbar.querySelector("[data-sidebar-toggle]");
    if (btn) return btn;
    var left = topbar.querySelector(".topbar-left");
    if (!left) {
      left = document.createElement("div");
      left.className = "topbar-left";
      while (topbar.firstChild && !(topbar.firstChild.classList && topbar.firstChild.classList.contains("topbar-right"))) {
        left.appendChild(topbar.firstChild);
      }
      topbar.insertBefore(left, topbar.firstChild);
    }
    btn = document.createElement("button");
    btn.type = "button";
    btn.className = "menu-btn";
    btn.setAttribute("data-sidebar-toggle", "");
    btn.setAttribute("aria-label", "Open menu");
    btn.innerHTML = "<span></span><span></span><span></span>";
    left.insertBefore(btn, left.firstChild);
    return btn;
  }

  function close() {
    document.body.classList.remove("sidebar-open");
  }
  function open() {
    document.body.classList.add("sidebar-open");
  }
  function toggle(e) {
    if (e) {
      e.preventDefault();
      e.stopPropagation();
    }
    document.body.classList.toggle("sidebar-open");
  }

  function onDocClick(e) {
    var t = e.target;
    if (!t || !t.closest) return;

    var toggleBtn = t.closest("[data-sidebar-toggle]");
    if (toggleBtn) {
      toggle(e);
      return;
    }

    if (t.closest("[data-sidebar-close]")) {
      close();
      return;
    }

    var navLink = t.closest(".sidebar a.nav-item, .sidebar a.nav-home-link");
    if (navLink && window.matchMedia("(max-width: 980px)").matches) {
      // Allow navigation; close drawer shortly after so the tap registers.
      setTimeout(close, 80);
    }
  }

  function boot() {
    if (!document.querySelector(".shell .sidebar")) return;
    ensureBackdrop();
    ensureToggle();
    if (!bound) {
      document.addEventListener("click", onDocClick, true);
      window.addEventListener("resize", function () {
        if (window.innerWidth > 980) close();
      });
      bound = true;
    }
  }

  window.inviteesShellMobileRefresh = function () {
    boot();
  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
  } else {
    boot();
  }
})();
