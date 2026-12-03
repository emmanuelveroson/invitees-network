# INVITEES NETWORK — Production checklist

## Done in platform
- Free trial removed (tenants start `active`)
- Resellers auto-link to invite/default/first tenant
- Path URL target: `https://inviteescard.com/wifi`
- MikroTik auto from `MIKROTIK_HOST` / `USER` / `PASS`
- GitHub repo `invitees-network` set **public** for clones

## Deploy under inviteescard.com/wifi (RodLine)

1. Pack: `powershell -File deploy/pack.ps1`
2. Extract zip into `public_html/wifi`
3. Copy `.env.example` → `.env` with `APP_URL=https://inviteescard.com/wifi` and `APP_BASE_PATH=/wifi`
4. Confirm `.htaccess` has `RewriteBase /wifi/` (pack enables this)
5. `php scripts/setup.php`
6. Set secrets: `RODSMS_API_KEY`, `RESEND_API_KEY`, `SNIPPE_*`, `MIKROTIK_*`
7. Captive portal: `https://inviteescard.com/wifi/pages/portal.html?tenant_id=1`

See [INVITEESCARD_WIFI_PATH.md](./INVITEESCARD_WIFI_PATH.md).
