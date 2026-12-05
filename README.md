# INVITEES NETWORK — WiFi Management System

Multi-tenant WiFi billing for Tanzanian operators — marketing site, dashboards, captive portal, and a **plain PHP** backend designed for shared cPanel hosting.

> Internal PHP namespace remains `DiMaria\*` for compatibility. The product brand is **INVITEES NETWORK** only.

## Quick start

Requires **PHP 8.1+** with PDO SQLite (or MySQL).

```bash
php scripts/setup.php
php -S 0.0.0.0:8080 router.php
```

Open `http://127.0.0.1:8080/` (or `/wifi` when path-hosted).

### Demo logins (password: `Password1!` after seed)

| Role | Identifier |
|---|---|
| Super Admin | set via `scripts/set_superadmin.php` / live operator email |
| Business Owner | register at `/pages/auth/register.html` |
| Agent / Reseller | created by Super Admin |

## Production

- URL: `https://inviteescard.com/wifi`
- Deploy under `public_html/wifi` on RodLine cPanel
- Fees: Super Admin → Commission Rules (service %, withdraw %, min withdraw)

## Key pages

| Path | Purpose |
|---|---|
| `/` | Marketing SPA |
| `/pages/portal.html` | Captive portal |
| `/pages/super-admin.html` | Owner / Super Admin |
| `/pages/sites.html` | Locations CRUD |
| `/pages/agent-admin.html` | Business owner console |
| `/api/*` | JSON API |

## Notes

- Do not deploy the legacy dump folder `WIFI BILLING SYSTEM 2026/` (ignored / removed).
- MikroTik credentials stay server-side only.
- Flutter/Laravel rewrite is tracked in `DEVELOPMENT_STATUS.md` and is not required for current production.
