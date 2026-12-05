$root = Split-Path -Parent $PSScriptRoot
$out = Join-Path $root 'invitees-network-deploy.zip'
if (Test-Path $out) { Remove-Item $out -Force }
$temp = Join-Path $env:TEMP ('invitees-pack-' + [guid]::NewGuid().ToString('n'))
New-Item -ItemType Directory -Path $temp | Out-Null

# Exclude dumps, captures, git, node_modules, secrets
robocopy $root $temp /E `
  /XD .git node_modules checks investigation.cany inbox app\node_modules "WIFI BILLING SYSTEM 2026" capture agent-tools agent-transcripts `
  /XF *.sqlite *.sqlite-journal feed.json usage.json craft.json invitees-network-deploy.zip .env .env.production.secrets build-activity.log *.apk `
  | Out-Null

# Enable subdirectory rewrite base for inviteescard.com/wifi
$ht = Join-Path $temp '.htaccess'
if (Test-Path $ht) {
  $c = Get-Content $ht -Raw
  $c = $c -replace '(?m)^# RewriteBase /wifi/$', 'RewriteBase /wifi/'
  Set-Content -Path $ht -Value $c -NoNewline
}

$envWifi = @"
APP_NAME="INVITEES NETWORK"
APP_URL=https://inviteescard.com/wifi
APP_BASE_PATH=/wifi
APP_ENV=production
APP_DEBUG=false
APP_KEY=change-me-to-a-long-random-string
DB_DRIVER=mysql
DB_HOST=localhost
DB_PORT=3306
DB_NAME=invitees_wifi
DB_USER=
DB_PASS=
SESSION_NAME=invitees_sess
TRIAL_DAYS=0
DEFAULT_TENANT_ID=1
DEFAULT_SELLER_COMMISSION=10
SMS_PROVIDERS=rodsms
SMS_SENDER_ID=INVITEES
RODSMS_SENDER_ID=INVITEES
RODSMS_API_KEY=
RESEND_API_KEY=
MAIL_FROM=noreply@inviteescard.com
MAIL_FROM_NAME="INVITEES NETWORK"
SNIPPE_API_VERSION=2026-01-25
SNIPPE_BASE_URL=https://api.snippe.sh
SNIPPE_WEBHOOK_URL=https://inviteescard.com/wifi/api/webhooks/snippe
SNIPPE_SECRET_KEY=
SNIPPE_API_KEY=
SNIPPE_WEBHOOK_SECRET=
WALLET_PAYOUT_MODE=auto
WALLET_WITHDRAW_APPROVAL_MIN_TZS=100000
FLOAT_ALERT_MIN_TZS=50000
REQUIRE_OTP_LOGIN=0
WHATSAPP_PROVIDER=off
WHATSAPP_TOKEN=
WHATSAPP_PHONE_ID=
WHATSAPP_INSTANCE=
WHATSAPP_API_URL=
BACKUP_OFFSITE=
BACKUP_FTP_HOST=
BACKUP_FTP_USER=
BACKUP_FTP_PASS=
BACKUP_FTP_PATH=/invitees-backups
BACKUP_S3_ENDPOINT=
BACKUP_S3_BUCKET=
BACKUP_S3_KEY=
BACKUP_S3_SECRET=
BACKUP_S3_REGION=auto
MIKROTIK_AUTO_PROVISION=true
MIKROTIK_NAME=Core-Auto
MIKROTIK_PORT=8728
MIKROTIK_TENANT_ID=1
MIKROTIK_HOST=
MIKROTIK_USER=admin
MIKROTIK_PASS=
"@
Set-Content -Path (Join-Path $temp '.env.wifi.example') -Value $envWifi

Compress-Archive -Path (Join-Path $temp '*') -DestinationPath $out -Force
Remove-Item $temp -Recurse -Force
$size = (Get-Item $out).Length
Write-Output "Created $out ($([math]::Round($size/1MB,1)) MB, RewriteBase /wifi enabled)"
