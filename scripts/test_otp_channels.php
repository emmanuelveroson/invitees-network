<?php
declare(strict_types=1);

/**
 * Report SMS/email OTP channel configuration (no secrets printed).
 * Usage: php scripts/test_otp_channels.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Forbidden: run from CLI only.\n";
    exit(1);
}

require dirname(__DIR__) . '/config/bootstrap.php';

use DiMaria\Services\MailService;
use DiMaria\Services\SmsService;

$sms = new SmsService();
$mail = new MailService();

$smsStatus = $sms->status();
$smsConfigured = (bool) array_filter($smsStatus, static fn($p) => !empty($p['configured']));

$resendSet = trim((string) env('RESEND_API_KEY', '')) !== '';
$rodsmsSet = trim((string) env('RODSMS_API_KEY', '')) !== '';
$mailFrom = (string) env('MAIL_FROM', '');
$sender = (string) env('RODSMS_SENDER_ID', env('SMS_SENDER_ID', ''));

echo "INVITEES NETWORK OTP channels\n";
echo "=============================\n";
echo 'SMS providers env : ' . (string) env('SMS_PROVIDERS', 'rodsms') . "\n";
echo 'SMS API key set   : ' . ($rodsmsSet ? 'yes' : 'NO — set RODSMS_API_KEY') . "\n";
echo 'SMS sender ID     : ' . ($sender !== '' ? $sender : '(empty)') . "\n";
echo 'SMS configured    : ' . ($smsConfigured ? 'yes' : 'no') . "\n";
echo 'Email API key set : ' . ($resendSet ? 'yes' : 'NO — set RESEND_API_KEY') . "\n";
echo 'MAIL_FROM         : ' . ($mailFrom !== '' ? $mailFrom : '(empty)') . "\n";
echo 'Email configured  : ' . ($mail->configured() ? 'yes' : 'no') . "\n";
echo "\n";
echo "Production checklist:\n";
echo "  - RESEND_API_KEY from Resend dashboard\n";
echo "  - Verify domain for MAIL_FROM in Resend\n";
echo "  - RODSMS_API_KEY + approved sender ID\n";
echo "  - Keep scripts/*.php CLI-only (scripts/.htaccess)\n";

exit(($smsConfigured && $mail->configured()) ? 0 : 1);
