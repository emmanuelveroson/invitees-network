#!/bin/bash
set -euo pipefail
PORT="${PORT:-8080}"

sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf || true
if grep -q '<VirtualHost' /etc/apache2/sites-available/000-default.conf; then
  sed -i "s/<VirtualHost \*:.*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf || true
fi

# Writable runtime storage (fixes SQLite "readonly database" under www-data)
mkdir -p /var/www/html/storage/logs /var/www/html/storage/cache /var/www/html/storage/data
# Drop root-owned DB from image/build so www-data can recreate it
find /var/www/html/storage -name '*.sqlite*' -user root -delete 2>/dev/null || true
chown -R www-data:www-data /var/www/html/storage
chmod -R 777 /var/www/html/storage

if [ -n "${RENDER_EXTERNAL_URL:-}" ]; then
  # Prefer custom domain when set
  export APP_URL="${APP_URL:-https://www.inviteescard.com}"
  if [ -z "${SNIPPE_WEBHOOK_URL:-}" ] || echo "${SNIPPE_WEBHOOK_URL}" | grep -Eqi 'localhost|127\.0\.0\.1|webhook\.site|onrender\.com'; then
    export SNIPPE_WEBHOOK_URL="${APP_URL%/}/api/webhooks/snippe"
  fi
fi

export DB_DRIVER="${DB_DRIVER:-sqlite}"
export DB_DATABASE="${DB_DATABASE:-storage/data/invitees.sqlite}"
export SMS_PROVIDERS="${SMS_PROVIDERS:-rodsms}"

run_as_web() {
  if command -v runuser >/dev/null 2>&1; then
    runuser -u www-data -- "$@"
  elif command -v su >/dev/null 2>&1; then
    su -s /bin/sh www-data -c "$*"
  else
    "$@"
  fi
}

# Bootstrap schema/seed as www-data so SQLite is writable by Apache
run_as_web php /var/www/html/scripts/setup.php || php /var/www/html/scripts/setup.php || true
chown -R www-data:www-data /var/www/html/storage
chmod -R 777 /var/www/html/storage

# Auto-register MikroTik from env (if provided)
run_as_web php /var/www/html/scripts/auto_mikrotik.php || php /var/www/html/scripts/auto_mikrotik.php || true

exec apache2-foreground
