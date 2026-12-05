# INVITEES NETWORK — Production checklist

## Pack & upload

1. Pack: `powershell -File deploy/pack.ps1`
2. Extract zip into `public_html/wifi`
3. Copy `.env.wifi.example` → `.env` (or merge into existing `.env`)
4. Confirm `.htaccess` has `RewriteBase /wifi/`
5. Run `php scripts/setup.php` on the server (CLI)

## Required secrets

| Key | Purpose |
|-----|---------|
| `APP_ENV=production` | Enables production webhook secret enforcement |
| `APP_DEBUG=false` | Hides OTP demo / traces |
| `APP_KEY` | Long random string (encrypts router passwords) |
| `SNIPPE_SECRET_KEY` / `SNIPPE_API_KEY` | Collections + payouts |
| `SNIPPE_WEBHOOK_SECRET` | **Required in production** |
| `SNIPPE_WEBHOOK_URL` | `https://inviteescard.com/wifi/api/webhooks/snippe` |
| `RODSMS_API_KEY` | OTP + alerts SMS |
| `RESEND_API_KEY` | OTP + alerts email |

## Optional channels

| Key | Purpose |
|-----|---------|
| `WHATSAPP_PROVIDER=meta\|ultramsg\|http` | WhatsApp alerts |
| `WHATSAPP_TOKEN` / `PHONE_ID` / `INSTANCE` / `API_URL` | Provider credentials |
| `BACKUP_OFFSITE=ftp\|s3` | Push backups off-server |
| `BACKUP_FTP_*` or `BACKUP_S3_*` | Off-site credentials |

## Cron (cPanel)

```
*/5 * * * * php /home/USER/public_html/wifi/scripts/cron/router_poll.php
*/15 * * * * php /home/USER/public_html/wifi/scripts/cron/session_expiry.php
15 2 * * * php /home/USER/public_html/wifi/scripts/cron/backup_db.php
```

## Smoke tests after deploy

1. `GET https://inviteescard.com/wifi/api/health`
2. Super Admin login + OTP
3. System Settings → Integrations (SMS/Email/WhatsApp/Payments/Off-site)
4. Portal: `.../pages/portal.html?tenant_id=1`
5. Create backup; confirm off-site status if configured
6. Allow browser notifications on a dashboard tab

## Captive portal

`https://inviteescard.com/wifi/pages/portal.html?tenant_id=1`  
Optional site filter: `&site_id=2`
