# Custom domain: www.inviteescard.com

## Current DNS (as of deploy)

| Host | Points to | Notes |
|------|-----------|--------|
| `www.inviteescard.com` | `inviteescard.com` → `91.204.209.30` (RodLine) | Live **Invitees Card** marketing site |
| NS | `ns1.rodlinehost.com` / `ns2.rodlinehost.com` | Manage DNS in RodLine / cPanel |

Do **not** point the apex/`www` A record at Render unless you intend to replace the Card site.

## Recommended for Wi‑Fi SaaS (Render)

1. In Render → **invitees-network** → Settings → Custom Domains → add:
   - `wifi.inviteescard.com` (preferred), or
   - `www.inviteescard.com` only if Card moves elsewhere
2. In RodLine DNS / cPanel Zone Editor:
   - **CNAME** `wifi` → `invitees-network.onrender.com`
3. Render → Verify domain (TLS auto-issues)
4. Set env on the service:
   - `APP_URL=https://wifi.inviteescard.com`
   - `SNIPPE_WEBHOOK_URL=https://wifi.inviteescard.com/api/webhooks/snippe`
   - `SMS_PROVIDERS=rodsms`
   - `DB_DATABASE=storage/data/invitees.sqlite`
   - Optional: `MIKROTIK_HOST`, `MIKROTIK_USER`, `MIKROTIK_PASS`

## If you truly want www on Render

1. Move/backup the Card site off `91.204.209.30`
2. Add `www.inviteescard.com` (+ apex) in Render Custom Domains
3. DNS at RodLine:
   - **CNAME** `www` → `invitees-network.onrender.com`
   - Apex **A** `@` → `216.24.57.1` (Render LB; remove stale AAAA)
4. Set `APP_URL` / Snippe webhook to `https://www.inviteescard.com`

## GitHub + Render deploy note

Render clone fails when the repo is **private** and GitHub is not linked:

`fatal: could not read Username for 'https://github.com'`

Fix: make `emmanuelveroson/invitees-network` **public**, or connect the GitHub account in Render → Account → GitHub, then Manual Deploy → Clear build cache & deploy.
