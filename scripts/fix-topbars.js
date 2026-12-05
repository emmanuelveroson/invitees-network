const fs = require("fs");
const path = require("path");
const dir = path.join(__dirname, "..", "pages");
const bad = [];
for (const f of fs.readdirSync(dir)) {
  if (!f.endsWith(".html")) continue;
  const t = fs.readFileSync(path.join(dir, f), "utf8");
  if (/topbar-right>\s*<\/div>\s*<div class="profile-menu"/.test(t)) bad.push(f);
  // unclosed topbar-left: topbar-left then topbar-right without closing div for title
  if (/topbar-left[\s\S]*?<div><h1[\s\S]*?<\/div>\s*<div class="topbar-right">/.test(t)
    && !/topbar-left[\s\S]*?<div><h1[\s\S]*?<\/div>\s*<\/div>\s*<div class="topbar-right">/.test(t)) {
    if (!bad.includes(f)) bad.push(f + " (maybe unclosed topbar-left)");
  }
}
console.log(bad.length ? bad.join("\n") : "ok");
