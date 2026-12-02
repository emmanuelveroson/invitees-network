#!/bin/bash
set -euo pipefail
PORT="${PORT:-8080}"

# Apache must listen on Render's assigned PORT
sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf || true
if grep -q '<VirtualHost' /etc/apache2/sites-available/000-default.conf; then
  sed -i "s/<VirtualHost \*:.*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf || true
fi

mkdir -p /var/www/html/storage/logs /var/www/html/storage/cache
chown -R www-data:www-data /var/www/html/storage || true
chmod -R 775 /var/www/html/storage || true

# If Render provides public HTTPS URL, seed runtime env for PHP (no secrets file required)
if [ -n "${RENDER_EXTERNAL_URL:-}" ]; then
  export APP_URL="${APP_URL:-$RENDER_EXTERNAL_URL}"
  if [ -z "${SNIPPE_WEBHOOK_URL:-}" ] || echo "${SNIPPE_WEBHOOK_URL}" | grep -Eqi 'localhost|127\.0\.0\.1|webhook\.site'; then
    export SNIPPE_WEBHOOK_URL="${RENDER_EXTERNAL_URL%/}/api/webhooks/snippe"
  fi
fi

# One-shot schema bootstrap for SQLite/MySQL when empty
if [ -f /var/www/html/scripts/setup.php ]; then
  php /var/www/html/scripts/setup.php || true
fi

exec apache2-foreground
