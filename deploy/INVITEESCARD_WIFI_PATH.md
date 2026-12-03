# Host INVITEES NETWORK at https://inviteescard.com/wifi

Card site stays on `https://www.inviteescard.com` (and apex).  
Wi‑Fi SaaS lives under the same domain at **`/wifi`**.

## Layout on RodLine (cPanel)

Upload the Wi‑Fi project into a folder next to the Card site, for example:

```
public_html/          ← Card (www)
public_html/wifi/     ← this repo (document root for /wifi)
```

Or use an Alias if the app lives outside `public_html`:

```apache
Alias /wifi /home/USER/invitees-network
<Directory /home/USER/invitees-network>
  AllowOverride All
  Require all granted
</Directory>
```

## Environment (`.env` inside `/wifi`)

```env
APP_URL=https://inviteescard.com/wifi
APP_BASE_PATH=/wifi
APP_DEBUG=false
SNIPPE_WEBHOOK_URL=https://inviteescard.com/wifi/api/webhooks/snippe
DB_DRIVER=mysql
# … RodSMS / Resend / Snippe / MikroTik secrets …
TRIAL_DAYS=0
```

## `.htaccess`

In `public_html/wifi/.htaccess`, set:

```apache
RewriteBase /wifi/
```

(Uncomment the existing `RewriteBase /wifi/` line shipped in the repo.)

## One-time setup

```bash
cd ~/public_html/wifi
php scripts/setup.php
# optional: php scripts/seed.php
```

Cron (paths adjusted to `/wifi`):

```
*/5 * * * * php /home/USER/public_html/wifi/scripts/cron/router_poll.php
```

## Verify

- https://inviteescard.com/wifi/
- https://inviteescard.com/wifi/api/health
- https://inviteescard.com/wifi/login
- https://inviteescard.com/wifi/pages/portal.html

Captive portal URL for MikroTik / Omada:

`https://inviteescard.com/wifi/pages/portal.html?tenant_id=YOUR_ID`

## Pack for upload

```powershell
powershell -File deploy/pack.ps1
```

Upload `invitees-network-deploy.zip` and extract into `public_html/wifi`.
