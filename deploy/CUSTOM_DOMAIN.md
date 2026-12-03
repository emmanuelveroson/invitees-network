# Custom domain: wifi.inviteescard.com

**Card site stays on** `https://www.inviteescard.com` (RodLine).  
**INVITEES NETWORK Wi‑Fi app** uses `https://wifi.inviteescard.com`.

## DNS (RodLine / cPanel Zone Editor)

| Type | Name | Value |
|------|------|--------|
| **CNAME** | `wifi` | `invitees-network.onrender.com` |

Remove any conflicting A/AAAA for `wifi`. Then in Render → invitees-network → Custom Domains → add `wifi.inviteescard.com` → Verify.

## Env (Render)

```
APP_URL=https://wifi.inviteescard.com
SNIPPE_WEBHOOK_URL=https://wifi.inviteescard.com/api/webhooks/snippe
SMS_PROVIDERS=rodsms
DB_DATABASE=storage/data/invitees.sqlite
DEFAULT_TENANT_ID=1
MIKROTIK_HOST=...
MIKROTIK_USER=admin
MIKROTIK_PASS=...
```

## GitHub ↔ Render

Repo must be **public** or GitHub must be connected to Render, otherwise clone fails:

`fatal: could not read Username for 'https://github.com'`
