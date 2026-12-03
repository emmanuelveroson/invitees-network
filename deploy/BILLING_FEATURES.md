# INVITEES NETWORK — Billing features

Brand: **INVITEES NETWORK**

## How it works

1. Guest opens captive portal → pays via Snippe or redeems voucher.
2. On paid: voucher issued, wallet credited, seller commission accrued, optional RodSMS.
3. MikroTik API (or Omada/RADIUS box) grants hotspot access.
4. Owner manages sessions, orders, sellers, packages from the console.

## New owner pages

| Page | Purpose |
|------|---------|
| `pages/sessions.html` | Live sessions, kick, +30m, block MAC |
| `pages/orders.html` | Payment desk (recheck / confirm / fail) |
| `pages/sellers.html` | Link resellers, lock/unlock |
| `pages/packages-manage.html` | CRUD packages |
| `pages/portal-settings.html` | Banner, care phone, SMS auto |
| `pages/voucher-print.html` | Batch print + QR |
| `pages/reseller.html` | Seller balance & invoices |

## API (session)

- `GET/POST /api/portal/settings`
- `POST /api/packages`, `POST /api/packages/delete`
- `GET /api/sessions`, `POST /api/sessions/disconnect|adjust|block|unblock`
- `GET /api/payments/orders`, `POST /api/payments/orders/manage`
- `POST /api/payments/gateways`
- `GET /api/vouchers/batches`, `GET /api/vouchers/print`
- `GET/POST /api/sellers*`, `GET /api/commission`, `POST /api/commission/pay`
- `GET /api/routers/health`, `GET /api/routers/setup`

## Mobile seller API

Base: `/api/m/...` with `Authorization: Bearer sk_…`

- `GET /m/info`, `POST /m/auth/login`, `GET /m/me`, `GET /m/packages`, `GET /m/vouchers`, `POST /m/vouchers/generate`, `GET /m/routers`

## Omada / FreeRADIUS

See `deploy/invitees-radius/` (Docker). Point Omada External Web Portal to:

`https://YOUR_HOST/pages/portal.html?tenant_id=ID`
