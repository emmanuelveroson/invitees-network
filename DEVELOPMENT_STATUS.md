# INVITEES NETWORK — Development Status

Updated: 2026-12-03

## Architecture decision (current)

**Production today is a custom PHP + MySQL/SQLite REST API and HTML/JS dashboards**, deployed at `https://inviteescard.com/wifi` on RodLine cPanel.

The long-term Laravel + Flutter stack from the commercial specification is **not yet bootstrapped** on this machine (PHP, Composer, Flutter/Dart CLIs are not installed). Rewriting production into Laravel/Flutter before those tools and a migration plan exist would break the live system.

**Strategy:** harden and extend the existing cPanel-compatible PHP platform in small phases; introduce Laravel/Flutter as a parallel track only after local tooling is available and APIs are stable.

---

## Existing feature inventory

| Area | Status |
|------|--------|
| Auth + roles (superadmin, bizowner, installer, reseller, manager) | Live |
| Multi-tenant businesses | Live |
| Multi-router per tenant (MikroTik API) | Live |
| Router poll / health / provision | Live |
| Packages + captive portal buy/redeem | Live |
| Vouchers generate/redeem/print | Live |
| Snippe payments + webhook | Live |
| Wallet ledger + withdraw fee % | Live |
| Platform fees (service % + withdraw %) in DB | Live |
| Minimum withdrawal (TZS) | **Added this phase** |
| Agent/reseller listing + commissions | Partial |
| Super Admin reports / commission rules / system settings | Partial |
| Marketing SPA landing (usage pricing) | Live |
| Sites / multi-location CRUD | Schema only |
| Audit logs / backups / 2FA | Missing |
| Real mobile-money payout rail after withdraw | Missing (ledger only) |
| Flutter Android/iOS | Missing |
| Laravel backend | Missing |

---

## Missing vs full commercial spec (priority)

### P0 — keep production safe
1. Minimum withdrawal + clear payout mode (**done this phase**).
2. Multi-router UX verification from one Super Admin / owner dashboard.
3. Payment reconciliation tools + failed payment recovery UI.
4. Audit log for fee changes and withdrawals.

### P1 — business operations
5. Sites/locations API + UI; packages/routers scoped by location.
6. Agent commission withdrawals with approval.
7. Refunds + payment reversal ledger.
8. Subscription/session auto-expiry cron hardening.
9. Router command queue + retry history.

### P2 — growth
10. Notifications (SMS/email/WhatsApp interfaces already partial).
11. Promotions / referral / free trial.
12. Owner analytics depth (by location).
13. Automated backups + restore docs.

### P3 — platform rewrite
14. Laravel Sanctum API + migrations mirroring current schema.
15. Flutter Riverpod admin (Web/Android/iOS) against same API.
16. Optional VPS MikroTik controller if cPanel outbound API is unreliable.

---

## Withdrawal assessment

- **Possible:** yes — `POST /api/wallet/withdraw` debits tenant wallet and records fee/net.
- **Fee:** live platform setting (default **6%**).
- **Minimum:** live platform setting (default **TZS 5,000**).
- **Limitation:** status is written `completed` as a **ledger entry**. There is no automatic Snippe/M-Pesa/Airtel **disbursement** yet. Treat as “request recorded / payable” until a payout provider is wired.

---

## Multi-router / multi-location assessment

- **Multi-router:** works — multiple `routers` rows per `tenant_id`; create/list/poll/provision from owner/super-admin APIs.
- **One dashboard:** Super Admin sees platform routers; business owner sees tenant routers.
- **Multi-location:** `sites` table exists but **no full CRUD API/UI**; portal is tenant-scoped (`?tenant_id=`), not site-scoped.

---

## Infrastructure requirements

| Need | Status |
|------|--------|
| cPanel PHP + MySQL | In use |
| Cron for router poll / expiry | Scripts present; must be scheduled on host |
| PHP/Composer locally | **Not installed** on current Windows agent |
| Flutter/Dart locally | **Not installed** |
| Redis / Docker / always-on workers | Avoided for shared hosting |

---

## Commands

```bash
# Local (when PHP available)
php -S 0.0.0.0:8080 router.php

# Smoke against production API
# (PowerShell) login + GET /api/fees + POST withdraw validation
```

Deploy path: `public_html/wifi` on RodLine cPanel.

---

## Current errors / blockers

- Local PHP/Composer/Flutter not available → cannot scaffold Laravel/Flutter or run PHPUnit here.
- Withdrawal is ledger-only until payout credentials exist.
- Sites/location product incomplete.

---

## Next development task

1. Add **audit_logs** table + log fee changes and withdrawals.
2. Add **sites** CRUD API + attach routers/packages to sites.
3. Add withdraw status `pending` → finance approval → `paid` before marking completed.
4. Install PHP + Composer locally (or CI) and begin Laravel mirror of `/api/*` without cutting over production until parity tests pass.
