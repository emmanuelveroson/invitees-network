# INVITEES WireGuard agent (`invitees-wg`)

cPanel/PHP on RodLine **cannot** host a WireGuard interface. Run this agent on a Linux VPS (or the same host as RADIUS) that can open **UDP 51820**.

## Quick start

```bash
cd deploy/invitees-wg
cp .env.example .env   # set WG_AGENT_TOKEN
docker compose up -d --build
docker compose logs -f | head   # copy WG_SERVER_PUBLIC_KEY=...
```

## Wire into wifi `.env` (cPanel app)

```env
WG_AGENT_URL=https://wg.your-vps.example:8787
WG_AGENT_TOKEN=same-as-compose
WG_ENDPOINT=your-vps.example:51820
WG_SERVER_PUBLIC_KEY=<from container logs>
WG_SUBNET=10.66.0.0/24
WG_ALLOWED_IPS=10.66.0.1/32
```

Put TLS in front of `:8787` (Caddy/nginx) in production.

## API

- `GET /health`
- `POST /peers` `{ id, public_key, allowed_ips, preshared_key? }`
- `GET /peers/{id}/status`
- `DELETE /peers/{id}`

Auth: `Authorization: Bearer $WG_AGENT_TOKEN`
