/* Mobile sidebar drawer for INVITEES NETWORK dashboards */
(function () {
  function ensureBackdrop() {
    let backdrop = document.querySelector(".sidebar-backdrop");
    if (!backdrop) {
      backdrop = document.createElement("div");
      backdrop.className = "sidebar-backdrop";
      backdrop.setAttribute("data-sidebar-close", "");
      const shell = document.querySelector(".shell");
      if (shell) shell.insertBefore(backdrop, shell.firstChild);
      else document.body.prepend(backdrop);
    }
    return backdrop;
  }

  function ensureToggle() {
    const topbar = document.querySelector(".topbar");
    if (!topbar) return null;
    let btn = topbar.querySelector("[data-sidebar-toggle]");
    if (btn) return btn;
    let left = topbar.querySelector(".topbar-left");
    if (!left) {
      left = document.createElement("div");
      left.className = "topbar-left";
      while (topbar.firstChild && !topbar.firstChild.classList?.contains("topbar-right")) {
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
  function toggle() {
    document.body.classList.toggle("sidebar-open");
  }

  function boot() {
    if (!document.querySelector(".shell .sidebar")) return;
    ensureBackdrop();
    const btn = ensureToggle();
    btn?.addEventListener("click", toggle);
    document.querySelectorAll("[data-sidebar-close]").forEach((el) => {
      el.addEventListener("click", close);
    });
    document.querySelectorAll(".sidebar .nav-item").forEach((link) => {
      link.addEventListener("click", () => {
        if (window.matchMedia("(max-width: 980px)").matches) close();
      });
    });
    window.addEventListener("resize", () => {
      if (window.innerWidth > 980) close();
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
  } else {
    boot();
  }
})();
