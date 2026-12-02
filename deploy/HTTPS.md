# Production HTTPS (item 4)

## What the app now does automatically
- On **Render**, `RENDER_EXTERNAL_URL` fills `APP_URL` and `SNIPPE_WEBHOOK_URL` (HTTPS).
- Platform env vars are **not overwritten** by a local `.env` file.
- Docker entrypoint listens on `$PORT`, runs `scripts/setup.php`, and keeps storage writable.
- Apache `.htaccess` forces HTTPS (except localhost) and routes `/api` + marketing SPA.

## Path A — Render (recommended for quick HTTPS)
1. Finish GitHub login (device code shown in terminal).
2. Create + push repo:
   ```powershell
   gh repo create invitees-network --private --source=. --remote=origin --push
   ```
3. Create web service (or open Blueprint):
   - https://dashboard.render.com/blueprints/new
   - Select the repo (uses `render.yaml` + `Dockerfile`)
4. In Render → Environment, set secrets: `RODSMS_API_KEY`, `BEEM_*`, `RESEND_API_KEY`, `MAIL_FROM`, `SNIPPE_SECRET_KEY`, `SNIPPE_WEBHOOK_SECRET`
5. After deploy, confirm:
   - `https://YOUR.onrender.com/api/health`
   - Snippe webhook = `https://YOUR.onrender.com/api/webhooks/snippe`

## Path B — RodLine Hosting
1. Upload `invitees-network-deploy.zip` (or `powershell -File deploy/pack.ps1`)
2. Set `APP_URL=https://your-domain.tz`
3. Set `SNIPPE_WEBHOOK_URL=https://your-domain.tz/api/webhooks/snippe`
4. MySQL + `php scripts/setup.php` — see `deploy/rodlinehost.md`

## Critical Snippe rule
`SNIPPE_WEBHOOK_URL` must be **public HTTPS**. Localhost / webhook.site is only for temporary local tests.
