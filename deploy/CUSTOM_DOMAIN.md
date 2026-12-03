# Custom URL: https://inviteescard.com/wifi

**Card site** stays on `https://www.inviteescard.com` (RodLine).  
**INVITEES NETWORK Wi‑Fi** is served under the same domain at **`/wifi`**.

See full steps: [INVITEESCARD_WIFI_PATH.md](./INVITEESCARD_WIFI_PATH.md)

## Env (RodLine `/wifi` folder)

```
APP_URL=https://inviteescard.com/wifi
APP_BASE_PATH=/wifi
SNIPPE_WEBHOOK_URL=https://inviteescard.com/wifi/api/webhooks/snippe
SMS_PROVIDERS=rodsms
TRIAL_DAYS=0
DEFAULT_TENANT_ID=1
MIKROTIK_HOST=...
MIKROTIK_USER=admin
MIKROTIK_PASS=...
```

## Optional: Render staging

You can still run a Docker staging service on Render (`*.onrender.com`) with `APP_URL` set to that Render URL and **without** `RewriteBase /wifi/`. Production for Card+WiFi is the RodLine path install above.
