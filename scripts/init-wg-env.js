const fs = require("fs");
const crypto = require("crypto");
const path = require("path");

const root = path.join(__dirname, "..");
const envPath = path.join(root, ".env");
const composeEnv = path.join(root, "deploy", "invitees-wg", ".env");

const token = crypto.randomBytes(24).toString("base64url");
let t = fs.existsSync(envPath) ? fs.readFileSync(envPath, "utf8") : "";

const block = [
  "",
  "# WireGuard agent (fill URL / ENDPOINT / SERVER_PUBLIC_KEY after docker compose on VPS)",
  "WG_AGENT_URL=",
  "WG_AGENT_TOKEN=" + token,
  "WG_ENDPOINT=",
  "WG_SERVER_PUBLIC_KEY=",
  "WG_SUBNET=10.66.0.0/24",
  "WG_ALLOWED_IPS=10.66.0.1/32",
  "WG_DNS=1.1.1.1",
  "WG_LISTEN_PORT=13231",
  "",
].join("\n");

if (/^\s*WG_AGENT_TOKEN=/m.test(t)) {
  // refresh token in place only if empty value
  t = t.replace(/^\s*WG_AGENT_TOKEN=\s*$/m, "WG_AGENT_TOKEN=" + token);
  if (!/^\s*WG_AGENT_TOKEN=.+/m.test(t)) {
    t = t.replace(/^\s*WG_AGENT_TOKEN=.*$/m, "WG_AGENT_TOKEN=" + token);
  }
  // ensure other keys exist
  for (const key of [
    "WG_AGENT_URL=",
    "WG_ENDPOINT=",
    "WG_SERVER_PUBLIC_KEY=",
    "WG_SUBNET=10.66.0.0/24",
    "WG_ALLOWED_IPS=10.66.0.1/32",
    "WG_DNS=1.1.1.1",
    "WG_LISTEN_PORT=13231",
  ]) {
    const name = key.split("=")[0];
    if (!new RegExp("^\\s*" + name + "=", "m").test(t)) {
      t = t.replace(/\s*$/, "") + "\n" + key + "\n";
    }
  }
  fs.writeFileSync(envPath, t);
  console.log("updated existing WG block in .env");
} else {
  fs.writeFileSync(envPath, t.replace(/\s*$/, "") + block);
  console.log("appended WG block to .env");
}

fs.writeFileSync(composeEnv, "WG_AGENT_TOKEN=" + token + "\n");
console.log("wrote deploy/invitees-wg/.env");
console.log("WG_AGENT_TOKEN=" + token);
console.log("");
console.log("Next on Linux VPS:");
console.log("  1) copy deploy/invitees-wg/ to the VPS");
console.log("  2) docker compose up -d --build");
console.log("  3) bash setup-from-logs.sh YOUR_VPS_IP");
console.log("  4) paste printed lines into cPanel wifi/.env");
