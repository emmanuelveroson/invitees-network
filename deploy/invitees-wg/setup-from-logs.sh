#!/usr/bin/env bash
# Run on the VPS after: docker compose up -d --build
# Prints the exact WG_* lines to paste into cPanel wifi/.env
set -euo pipefail
cd "$(dirname "$0")"
TOKEN="$(grep -E '^WG_AGENT_TOKEN=' .env 2>/dev/null | cut -d= -f2- || true)"
if [[ -z "${TOKEN}" ]]; then
  echo "Missing deploy/invitees-wg/.env with WG_AGENT_TOKEN" >&2
  exit 1
fi
PUB="$(docker compose logs --no-color 2>/dev/null | grep -oE 'WG_SERVER_PUBLIC_KEY=[A-Za-z0-9+/=]+' | tail -1 | cut -d= -f2- || true)"
if [[ -z "${PUB}" ]]; then
  PUB="$(docker exec invitees-wg cat /etc/wireguard/wg0.pub 2>/dev/null | tr -d '\r\n' || true)"
fi
HOST="${1:-}"
if [[ -z "${HOST}" ]]; then
  HOST="$(curl -4 -s ifconfig.me || curl -4 -s icanhazip.com || echo YOUR_VPS_IP)"
fi
echo
echo "# --- paste into public_html/wifi/.env ---"
echo "WG_AGENT_URL=http://${HOST}:8787"
echo "WG_AGENT_TOKEN=${TOKEN}"
echo "WG_ENDPOINT=${HOST}:51820"
echo "WG_SERVER_PUBLIC_KEY=${PUB}"
echo "WG_SUBNET=10.66.0.0/24"
echo "WG_ALLOWED_IPS=10.66.0.1/32"
echo "WG_DNS=1.1.1.1"
echo "WG_LISTEN_PORT=13231"
echo "# Prefer https://wg.yourdomain:8787 behind Caddy/nginx in production"
echo
if [[ -n "${PUB}" ]]; then
  echo "OK: server public key found"
else
  echo "WARN: could not read public key — run: docker compose logs | grep WG_SERVER_PUBLIC_KEY" >&2
fi
