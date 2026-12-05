/**
 * Sweep admin HTML pages onto shared role shell (NETWORK/FINANCE nav).
 * Run: node scripts/patch-role-shell.js
 */
const fs = require("fs");
const path = require("path");

const pagesDir = path.join(__dirname, "..", "pages");
const V = "20261204wg";

const SA_PAGES = new Set([
  "super-admin.html",
  "tenants.html",
  "agents.html",
  "commission-rules.html",
  "reports.html",
  "system-settings.html",
]);

const OWNER_PAGES = new Set([
  "agent-admin.html",
  "vouchers.html",
  "wallet.html",
  "sites.html",
  "customers.html",
  "orders.html",
  "packages-manage.html",
  "sellers.html",
  "sessions.html",
  "portal-settings.html",
  "payment-settings.html",
  "support.html",
  "router-health.html",
]);

const ROLE_PAGES = new Set([
  "manager.html",
  "reseller.html",
  "agent-installer.html",
]);

const SKIP = new Set([
  "portal.html",
  "plans.html",
  "pricing.html",
  "demo.html",
  "status.html",
  "terms.html",
  "privacy.html",
  "voucher-print.html",
]);

function sidebar(kind, title) {
  const navAttr =
    kind === "sa" ? "data-sa-nav" : kind === "owner" ? "data-owner-nav" : "data-role-nav";
  return `<div class="sidebar-backdrop" data-sidebar-close></div>
  <aside class="sidebar">
    <div class="brand">
      <div class="brand-mark brand-mark-logo"><img src="../assets/brand/invitees-network-logo.png" alt="INVITEES NETWORK" /></div>
      <div class="brand-name">INVITEES<span id="consoleLabel">${title}</span></div>
    </div>
    <a class="nav-home-link" href="../"><i data-lucide="arrow-left" style="width:13px;height:13px"></i> Home</a>
    <div ${navAttr}></div>
    <div class="sidebar-spacer"></div>
    <div class="workspace-chip" data-workspace-chip>
      <span class="ws-dot" aria-hidden="true"></span>
      <div class="ws-meta">
        <div class="ws-title">${title}</div>
        <div class="ws-sub">INVITEES NETWORK</div>
      </div>
    </div>
  </aside>`;
}

function ensureScripts(html, file) {
  const needed = [
    `../assets/js/sa-nav.js?v=${V}`,
    `../assets/js/owner-nav.js?v=${V}`,
    `../assets/js/role-shell.js?v=${V}`,
    `../assets/js/shell-mobile.js?v=${V}`,
  ];
  let out = html;
  for (const src of needed) {
    if (!out.includes(src.split("?")[0])) {
      // insert before dashboard.js or before first inline script at end
      if (out.includes("dashboard.js")) {
        out = out.replace(
          /(<script src="\.\.\/assets\/js\/dashboard\.js[^"]*"><\/script>)/,
          `<script src="${src}"></script>\n$1`
        );
      } else if (out.includes("auth.js")) {
        out = out.replace(
          /(<script src="\.\.\/assets\/js\/auth\.js[^"]*"><\/script>)/,
          `$1\n<script src="${src}"></script>`
        );
      }
    }
  }
  // bump css/js cache versions on this page
  out = out.replace(/\?v=20261204(?:ft|rl)/g, `?v=${V}`);
  // mount shell
  const mount = `if(window.inviteesMountRoleShell) inviteesMountRoleShell({ active: '${file}', workspace: 'Workspace' });`;
  if (!out.includes("inviteesMountRoleShell")) {
    if (out.includes("DOMContentLoaded")) {
      out = out.replace(
        /document\.addEventListener\(\s*['"]DOMContentLoaded['"]\s*,\s*(?:async\s*)?\(\)\s*=>\s*\{/,
        (m) => `${m}\n    ${mount}`
      );
    } else {
      out = out.replace(
        "</body>",
        `<script>document.addEventListener('DOMContentLoaded',()=>{ ${mount} });</script>\n</body>`
      );
    }
  }
  return out;
}

function patchTopbar(html) {
  let out = html;
  // ensure menu button in topbar-left if missing
  if (!out.includes("data-sidebar-toggle") && out.includes('class="topbar"')) {
    out = out.replace(
      /<div class="topbar">\s*<div>/,
      `<div class="topbar">
      <div class="topbar-left">
        <button type="button" class="menu-btn" data-sidebar-toggle aria-label="Open menu"><span></span><span></span><span></span></button>
        <div>`
    );
    // close topbar-left - rough: after first </div></div> of title block - skip if already complex
  }
  // remove theme-switch blocks on ops pages
  out = out.replace(/<div class="theme-switch">[\s\S]*?<\/div>\s*/g, "");
  // ops-body
  out = out.replace(/<body([^>]*)>/, (m, attrs) => {
    if (/ops-body/.test(attrs)) return m;
    if (/class=/.test(attrs)) return `<body${attrs.replace(/class="/, 'class="ops-body ')}>`;
    return `<body class="ops-body"${attrs}>`;
  });
  return out;
}

function replaceAside(html, kind, title) {
  const re = /(?:<div class="sidebar-backdrop"[^>]*><\/div>\s*)?<aside class="sidebar">[\s\S]*?<\/aside>/i;
  if (!re.test(html)) return html;
  return html.replace(re, sidebar(kind, title));
}

const files = fs.readdirSync(pagesDir).filter((f) => f.endsWith(".html"));
let n = 0;
for (const file of files) {
  if (SKIP.has(file)) continue;
  if (file === "router-health.html") continue; // already rewritten
  const fp = path.join(pagesDir, file);
  let html = fs.readFileSync(fp, "utf8");
  let kind = null;
  let title = "Console";
  if (SA_PAGES.has(file)) {
    kind = "sa";
    title = "Super Admin";
  } else if (OWNER_PAGES.has(file)) {
    kind = "owner";
    title = "Owner";
  } else if (ROLE_PAGES.has(file)) {
    kind = "role";
    title = file.startsWith("manager")
      ? "Manager"
      : file.startsWith("reseller")
        ? "Reseller"
        : "Agent";
  } else if (html.includes("data-theme=\"ops\"") && html.includes("class=\"sidebar\"")) {
    kind = "owner";
    title = "Console";
  } else {
    continue;
  }

  html = replaceAside(html, kind, title);
  html = patchTopbar(html);
  html = ensureScripts(html, file);
  // strip leftover Platform / Navigate / Biashara labels outside injectors (already removed with aside)
  fs.writeFileSync(fp, html);
  n++;
  console.log("patched", file, kind);
}
console.log("done", n);
