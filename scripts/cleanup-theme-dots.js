const fs = require("fs");
const path = require("path");
const dir = path.join(__dirname, "..", "pages");
for (const f of fs.readdirSync(dir)) {
  if (!f.endsWith(".html") || f === "portal.html") continue;
  const p = path.join(dir, f);
  let t = fs.readFileSync(p, "utf8");
  const before = t;
  t = t.replace(/\s*<div class="theme-dot"[^>]*>\s*<\/div>/g, "");
  if (t !== before) {
    fs.writeFileSync(p, t);
    console.log("cleaned", f);
  }
}
