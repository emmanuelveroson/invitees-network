# Deploy INVITEES NETWORK on RodLine Hosting (HTTPS)

Portal: https://rodlinehost.com/login  
Support: WhatsApp +255 769 500 302 · info@rodline.co.tz

## 1. Hosting
- PHP **8.1+**, MySQL, Apache with `mod_rewrite`
- Point domain / subdomain document root to this project folder

## 2. Database
cPanel → MySQL Databases → create DB + user → grant ALL.

## 3. Upload
ZIP the project (exclude `storage/*.sqlite`, `.git`, `node_modules`) and extract into `public_html` (or subdomain folder).

Or run locally:

```powershell
powershell -File deploy/pack.ps1
```

Upload `invitees-network-deploy.zip`.

## 4. Environment
Copy `.env.example` → `.env` and set:

```env
APP_URL=https://inviteescard.com/wifi
APP_BASE_PATH=/wifi
APP_DEBUG=false
DB_DRIVER=mysql
DB_HOST=localhost
DB_NAME=...
DB_USER=...
DB_PASS=...
RODSMS_API_KEY=...
RODSMS_SENDER_ID=INVITEES
SMS_PROVIDERS=rodsms
RESEND_API_KEY=...
MAIL_FROM=noreply@inviteescard.com
SNIPPE_SECRET_KEY=...
SNIPPE_WEBHOOK_SECRET=...
SNIPPE_WEBHOOK_URL=https://inviteescard.com/wifi/api/webhooks/snippe
MIKROTIK_HOST=
MIKROTIK_USER=admin
MIKROTIK_PASS=
TRIAL_DAYS=0
```

`SNIPPE_WEBHOOK_URL` **must be HTTPS** or package USSD charges will fail.

For the Card+WiFi path layout (`public_html/wifi`), follow [INVITEESCARD_WIFI_PATH.md](./INVITEESCARD_WIFI_PATH.md).

## 5. Setup once
SSH or cPanel Terminal:

```bash
php scripts/setup.php
php scripts/seed.php   # optional demo accounts
php scripts/set_superadmin.php
php scripts/test_otp_channels.php   # confirm SMS + email keys (no secrets printed)
```

Keep `scripts/.htaccess` deployed so setup/seed cannot run from the browser (CLI only).  
If Super Admin OTP does not arrive: restore `RODSMS_API_KEY`, `RESEND_API_KEY`, and a Resend-verified `MAIL_FROM` domain in `.env`, then re-run `test_otp_channels.php`.

## 6. Cron (cPanel → Cron Jobs)
```
*/5 * * * * php /home/USER/public_html/scripts/cron/router_poll.php
0 * * * * php /home/USER/public_html/scripts/cron/trial_expiry.php
```

## 7. WireGuard agent (remote MikroTik without public IP)

cPanel cannot host WireGuard. On a Linux VPS:

```bash
cd deploy/invitees-wg && cp .env.example .env && docker compose up -d --build
```

Copy `WG_SERVER_PUBLIC_KEY` from container logs into wifi `.env` with `WG_AGENT_URL`, `WG_AGENT_TOKEN`, `WG_ENDPOINT`. See [invitees-wg/README.md](./invitees-wg/README.md).

Provision wizard: **Routers & Health** → Label → Enroll tunnel → download `.rsc` → Connect API → Provision hotspot.

## 8. MikroTik captive portal
1. In app → **Routers**: Label device, enroll WireGuard (or set LAN host), API user/password  
2. Click **Provision portal** (adds walled-garden for your domain)  
3. On MikroTik Hotspot Server Profile, set login HTML / redirect users to:  
   `https://your-domain.tz/pages/portal.html?tenant_id=YOUR_ID`  
4. After voucher/payment, system creates Hotspot user `username=password=VOUCHER_CODE`

## 9. Verify
- `https://inviteescard.com/wifi/api/health`
- Buy package on portal → USSD on phone
- Redeem voucher → MikroTik user created (if API reachable)
