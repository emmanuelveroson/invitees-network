# INVITEES NETWORK — Development Status

Updated: 2026-12-05

## Architecture

Production is a **custom PHP + MySQL/SQLite** REST API with HTML/JS dashboards at `https://inviteescard.com/wifi` (RodLine cPanel). Laravel/Flutter remain a later parallel track.

## Live inventory

| Area | Status |
|------|--------|
| Auth + roles + OTP 2FA | Live |
| Multi-tenant + sites CRUD | Live |
| Captive portal + vouchers | Live (optional `?site_id=` package filter) |
| MikroTik + WireGuard path | Live (API passwords encrypted with APP_KEY) |
| Collections + webhooks | Live (webhook secret required in production) |
| Wallet auto mobile-money payout | Live |
| Withdrawal approval threshold | Live |
| Payment refunds | Live |
| Seller commission withdraw | Live |
| Audit logs + backups + session expiry cron | Live |
| In-app notifications + SMS/email alerts | Live |
| Reconciliation snapshot (Super Admin) | Live |
| Flutter / Laravel rewrite | Not started |

## Ops checklist

1. Set `APP_ENV=production`, strong `APP_KEY`, `SNIPPE_WEBHOOK_SECRET`.
2. Schedule crons: `router_poll.php`, `session_expiry.php` (or legacy `trial_expiry.php`), `backup_db.php`.
3. Keep payout float above `FLOAT_ALERT_MIN_TZS`.
4. Deploy latest `app/dist` + `pages` + `api` + `app/Services`.

## Alert channels

- SMS + email + in-app notifications: Live
- Browser notifications (dashboard permission + poll): Live (`sw.js`, `invitees-push.js`)
- WhatsApp (Meta / Ultramsg / HTTP webhook): Live when `WHATSAPP_PROVIDER` configured
- Off-site backups (FTP / S3-compatible): Live when `BACKUP_OFFSITE` configured

## Remaining optional upgrades

- Firebase/APNs mobile push (needs native apps)
- Laravel/Flutter product rewrite
