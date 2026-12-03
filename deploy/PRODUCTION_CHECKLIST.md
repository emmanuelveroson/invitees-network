# INVITEES NETWORK — Production checklist

## Done in platform
- Free trial removed (tenants start `active`)
- Resellers auto-link to invite/default/first tenant
- `APP_URL` target: `https://wifi.inviteescard.com`
- MikroTik auto from `MIKROTIK_HOST` / `USER` / `PASS`
- GitHub repo `invitees-network` set **public** for Render clones

## You still set once (secrets / DNS)

1. **DNS (RodLine Zone Editor)**  
   CNAME `wifi` → `invitees-network.onrender.com`

2. **Render → Custom Domains**  
   Add `wifi.inviteescard.com` → Verify

3. **Render → Environment (secrets)**  
   `MIKROTIK_HOST`, `MIKROTIK_USER`, `MIKROTIK_PASS`  
   `RODSMS_API_KEY`, `RESEND_API_KEY`, `SNIPPE_SECRET_KEY`, `SNIPPE_WEBHOOK_SECRET`

4. Captive portal URL on MikroTik:  
   `https://wifi.inviteescard.com/pages/portal.html?tenant_id=1`
