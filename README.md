# Di Maria Wi-Fi Platform

Multi-tenant WiFi billing SaaS for Tanzanian ISPs — marketing site, dashboards, captive portal UI, and a **plain PHP backend** (no framework).

## Quick start (backend + frontend)

Requires **PHP 8.1+** with PDO SQLite (or MySQL).

```bash
# 1) Create .env, database, and demo accounts
php scripts/setup.php

# 2) Serve the app (static files + /api)
php -S 0.0.0.0:8080 router.php
```

Open `http://127.0.0.1:8080/`

### Demo logins (password for all: `Password1!`)
| Role | Identifier | Extra |
|---|---|---|
| Super Admin | `admin@dimaria.wifi` | — |
| Business Owner | `owner@mlimani.wifi` | — |
| Agent | `agent@dimaria.wifi` | Reference `REF-AG-4471` |
| Reseller | `reseller@mlimani.wifi` | — |

OTPs are written to `storage/logs/otp.log` when BEEM SMS keys are empty. In `APP_DEBUG=true`, register/forgot responses may also include `otp_demo`.

## Open frontend only
You can still open **`index.html`** as static files for UI review. Auth prefers `/api` when the PHP server is running.

## Backend layout

| Path | Purpose |
|---|---|
| `config/` | `.env` loader + bootstrap |
| `app/` | Auth, wallet, vouchers, payments, SMS, MikroTik stub |
| `api/index.php` | JSON API (`/api/auth/*`, `/api/wallet`, `/api/vouchers`, …) |
| `sql/` | MySQL + SQLite schemas |
| `scripts/setup.php` | Install schema + seed |
| `scripts/cron/` | Trial expiry + router poll stubs |
| `router.php` | PHP built-in server entry |

### API surface (session cookie auth)
- `POST /api/auth/register|login|logout|otp/verify|forgot|reset`
- `GET  /api/auth/me`
- `GET  /api/tenants` (superadmin)
- `GET  /api/routers|packages|vouchers|wallet|payments/gateways|tickets|plans`
- `POST /api/vouchers/generate|redeem`, `/api/wallet/withdraw`, `/api/payments/charge`, `/api/tickets`

Copy `.env.example` → `.env` to switch `DB_DRIVER=mysql`, add BEEM / payment keys, etc.

## Full page map

| File | What it is |
|---|---|
| `pages/auth/login.html` | Login — role tabs (Super Admin / Business Owner / Agent / Reseller) |
| `pages/auth/register.html` | Sign up — free trial messaging, no plan/payment required upfront |
| `pages/auth/verify-otp.html` | 6-digit SMS code (signup + password reset) |
| `pages/auth/forgot-password.html` / `reset-password.html` | Password reset flow |
| `pages/pricing.html` | **Public** pricing page — Starter/Business/Economic + free trial CTA |
| `pages/super-admin.html` | Super Admin dashboard |
| `pages/tenants.html` | **Multi-tenant list** — plan, usage vs. limits, data-isolation badge per tenant |
| `pages/router-health.html` | **Live router health** — WireGuard tunnel, RADIUS, PPPoE, bandwidth, sessions per router |
| `pages/support.html` | **Support ticketing** — SMS(BEEM)/Email/WhatsApp channel, priority, status |
| `pages/payment-settings.html` | **Multi-gateway payments** — Selcom (primary), ClickPesa, AzamPay, Pesapal, mobile money, with fallback order |
| `pages/wallet.html` | **Di Maria Pay** — balance, withdraw with live 5% fee calculator, transaction history |
| `pages/plans.html` | Subscription plan management (Super Admin) — Starter/Business/Economic, limits, MRR |
| `pages/agent-admin.html` | **Business Owner** dashboard (owns the hotspot/ISP business) |
| `pages/agent-installer.html` | **Agent** dashboard — the installer/technician role. Installs the system for a Business Owner (remotely), verified by a Super Admin-issued Reference Number, earns **1% monthly recurring commission** on that business's payments |
| `pages/reseller.html` | Reseller dashboard |
| `pages/manager.html` | **Staff/Manager view** — not a separate login. A lower-permission view *inside* the Business Owner dashboard for staff who shouldn't see wallet/payment-gateway settings |
| `pages/vouchers.html` | Voucher generator |
| `pages/portal.html` | Customer captive portal (no login — this is what WiFi customers see) |
| `pages/status.html` | Customer connected/status page |

`router-health.html`, `support.html`, `payment-settings.html` and `wallet.html` are shared: Super Admin sees the platform-wide view, a Business Owner sees their own tenant's view (the page detects the logged-in role and relabels itself automatically).

## Roles, and why there are only 4 logins now

Earlier drafts had 6 separate homepage login cards (Super Admin, Agent/Admin, Voucher Generator, Reseller, Manager, Customer Portal/Status). That was more than real multi-tenant SaaS products expose. It's now down to what's actually distinct:

- **Super Admin** — platform owner, manages every tenant.
- **Business Owner** *(renamed from "Agent/Admin")* — owns a hotspot/ISP business. Vouchers are a page inside this dashboard, not a separate login.
- **Agent** *(new)* — a commission-earning installer/technician. Not the same person as a "Business Owner". An Agent installs the platform for a Business Owner (including remotely, and can help with maintenance afterwards), and earns **1% of that business's monthly payments, ongoing** — for as long as the business keeps paying. Agent accounts are **not self-registered** — they're created and approved by a Super Admin (see the new "Agents (Wasakinishaji)" section at the bottom of `pages/tenants.html`), each with a unique **Reference Number**. At login, selecting the "Agent" role tab reveals a Reference Number field that gets verified against the Super Admin's approved list before the session is granted — see `pages/auth/login.html` and `assets/js/auth.js`.
- **Reseller** — sells vouchers to end customers, earns per-sale commission. Distinct from Agent: a Reseller sells access codes; an Agent installs and maintains the platform itself.
- **Manager** is *not* a separate login anymore — it's a reduced-permission internal view of the Business Owner dashboard (`pages/manager.html`, reachable from the "Staff" link in the Business Owner sidebar), for staff who shouldn't see Wallet or Payment Gateway settings.
- **Customer Portal / Status** — not staff logins at all, these are what WiFi customers see.


## The SaaS layer, in plain terms

- **Multi-tenant + strict data isolation** — `pages/tenants.html` lists every ISP/agent on the platform with a "Data Imetengwa" (isolated) badge. In the real backend this means every query is scoped by `tenant_id` — no tenant can ever read another tenant's customers, routers, vouchers or money.
- **Router health monitoring** — `pages/router-health.html` shows, per router: online/offline, WireGuard tunnel status, RADIUS status, PPPoE subscriber count, live sessions, and bandwidth usage against a cap.
- **RADIUS + PPPoE automation over a secure tunnel** — the design assumes each router connects to the platform over a WireGuard tunnel (not just an open API), so RADIUS and PPPoE get configured automatically when a router is added — no manual MikroTik scripting.
- **Multiple payment gateways with fallback** — `pages/payment-settings.html` lets you enable Selcom, ClickPesa, AzamPay and Pesapal (plus mobile money and card underneath them), pick a primary, and set a fallback order so a failed transaction on one gateway is retried on the next automatically.
- **Di Maria Pay wallet, 5% withdrawal fee** — `pages/wallet.html` is the platform's own payout system: balance, a withdraw form with a **live 5% fee calculator** (amount → fee → net you receive, shown before confirming), and transaction history. This fee is the platform's revenue line, same role as "RodLink Pay" in the product you compared against.
- **Support ticketing + SMS/Email alerts** — `pages/support.html`: ticket list with priority/channel/status; every new ticket or reply is meant to trigger an SMS (via BEEM) and an email automatically.
- **Subscription plans + 7-day free trial** — `pages/plans.html` (manage) and `pages/pricing.html` (public): Starter (TZS 15,000/mo — 200 customers, 1 router, 1 site, 2 staff), Business (TZS 25,000/mo — 400 customers, 10 routers, 10 sites, 10 staff), Economic (TZS 35,000/mo — 1,000 customers, 20 routers, 16 sites, 20 staff). Every new tenant gets 7 days free with no payment or plan choice required up front.

## How the demo login works
This is a **static front-end** — there's no server yet, so `assets/js/auth.js` simulates a session using `localStorage`:
- Logging in stores `{ role, name }` and redirects to the right dashboard.
- Every protected page calls `dimariaGuard('role')` (or `dimariaGuard()` for any logged-in role) on load — no session means an instant redirect back to login. Try opening a dashboard URL directly without logging in first.
- The profile-chip dropdown on every dashboard has a working **Logout**.
- Sign up → OTP verify → login, and Forgot password → OTP verify → reset password → login are both clickable end-to-end (OTP accepts any 6 digits for now).

## "Bado hakuna mtumiaji" — Demo vs Hali Halisi toggle
Super Admin, Business Owner and Reseller dashboards have a **Demo / Hali Halisi** switch. "Hali Halisi" hides the sample numbers and shows the real first-time/empty state instead (e.g. *"Bado hakuna mteja aliyeungana... Ongeza router yako ya kwanza"*). In production this toggle disappears — the page just renders whatever's really in the database, empty or not.

## Themes
- **Serengeti** — light, warm-professional, teal & gold.
- **Usiku** — dark glassmorphism, neon teal/violet glow (default).
- **Anga** — vivid gradient theme, glossy extruded 3D cards.
- **Zanzibar** *(new)* — warm cream background, black nav, amber/orange accent, editorial studio look — inspired by the reference site the client shared (yusouf.dev). Light theme like Serengeti, but a distinctly different palette and mood, closer to the coastal/portfolio aesthetic requested.

All 4 themes are pure CSS variables in `assets/css/theme.css`, and every page — including all 5 auth screens and all 7 new SaaS pages — respects all 4.

## Stack
Static HTML + CSS variables + vanilla JS. Chart.js, Lucide icons and Google Fonts load from CDN. No build step.

## Integrations

| Service | Env keys | Docs |
|---|---|---|
| **RodSMS** (primary SMS) | `RODSMS_API_KEY`, `RODSMS_SENDER_ID` | https://rodsms.com/docs |
| **Beem** SMS | `BEEM_ACCESS_KEY` / `BEEM_API_KEY`, `BEEM_SECRET_KEY` | https://docs.beem.africa/ |
| **Resend** email | `RESEND_API_KEY`, `MAIL_FROM` | https://resend.com/docs/introduction |
| **Snippe** payments | `SNIPPE_API_KEY` + `/api/webhooks/snippe` | https://docs.snippe.sh/docs/2026-01-25 |
| **RodLine Hosting** | MySQL + cPanel | `deploy/rodlinehost.md` |

SMS failover: `SMS_PROVIDERS=rodsms,beem`

## Still to wire for production go-live
- Real MikroTik RouterOS API (`app/Router/MikroTikClient.php` is a stub)
- Use approved Sender ID `INVITEES` on RodSMS; set a verified Resend `MAIL_FROM` domain
- Bind each dashboard screen to `/api` live data
- Deploy on RodLine Hosting (`deploy/rodlinehost.md`)

## What's new in this pass
- Plain PHP backend + RodSMS/Beem SMS failover, Resend mail, Snippe mobile-money payments
- Frontend auth wired to `/api` via `assets/js/api.js` + `auth.js`
- Marketing landing rebuilt RodLink-style; old role overview at `pages/demo.html`
