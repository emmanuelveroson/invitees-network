<?php
declare(strict_types=1);

/**
 * Live OTP channel test (SMS + email). CLI only.
 * Usage: php scripts/test_otp_send.php
 * Optional: php scripts/test_otp_send.php 255655065009 you@example.com
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Forbidden: run from CLI only.\n";
    exit(1);
}

require dirname(__DIR__) . '/config/bootstrap.php';

use DiMaria\Database;
use DiMaria\Services\MailService;
use DiMaria\Services\SmsService;

$pdo = Database::pdo();
$phoneArg = isset($argv[1]) ? preg_replace('/\D+/', '', (string) $argv[1]) : '';
$emailArg = isset($argv[2]) ? trim((string) $argv[2]) : '';

$sa = $pdo->query("SELECT id, email, phone FROM users WHERE role = 'superadmin' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;

$phone = $phoneArg !== '' ? $phoneArg : preg_replace('/\D+/', '', (string) ($sa['phone'] ?? ''));
$email = $emailArg !== '' ? $emailArg : trim((string) ($sa['email'] ?? ''));

if (str_starts_with($phone, '0') && strlen($phone) === 10) {
    $phone = '255' . substr($phone, 1);
}

if ($phone === '') {
    fwrite(STDERR, "No phone available for OTP test.\n");
    exit(1);
}

$code = (string) random_int(100000, 999999);
$sms = new SmsService();
$mail = new MailService();

echo "INVITEES NETWORK OTP live send\n";
echo "==============================\n";
echo 'Phone target : ' . (strlen($phone) > 4 ? str_repeat('*', max(0, strlen($phone) - 4)) . substr($phone, -4) : '****') . "\n";
echo 'Email target : ' . ($email !== '' ? preg_replace('/(^.).*(@.*$)/', '$1***$2', $email) : '(none)') . "\n";

$smsRes = $sms->sendOtp($phone, $code, 'login-test');
$smsOk = !empty($smsRes['ok']);
echo 'SMS ok       : ' . ($smsOk ? 'yes' : 'NO') . "\n";
echo 'SMS message  : ' . (string) ($smsRes['message'] ?? '') . "\n";

$emailOk = false;
$emailMsg = 'skipped (no email)';
if ($email !== '') {
    $mins = (int) env('OTP_TTL_MINUTES', 10);
    $html = '<p>INVITEES NETWORK OTP channel test</p>'
        . '<p style="font-size:24px;font-weight:800;letter-spacing:3px;">' . htmlspecialchars($code) . '</p>'
        . '<p>Valid for ' . $mins . ' minutes. Ignore if you did not request this.</p>';
    $mailRes = $mail->send(
        $email,
        'INVITEES NETWORK OTP test',
        $html,
        "INVITEES NETWORK OTP test: {$code}. Valid for {$mins} minutes."
    );
    $emailOk = !empty($mailRes['ok']);
    $emailMsg = (string) ($mailRes['message'] ?? '');
}
echo 'Email ok     : ' . ($email === '' ? 'skipped' : ($emailOk ? 'yes' : 'NO')) . "\n";
echo 'Email message: ' . $emailMsg . "\n";

if ((bool) env('APP_DEBUG', false)) {
    echo 'Debug code   : ' . $code . "\n";
}

$ok = $smsOk && ($email === '' || $emailOk);
exit($ok ? 0 : 1);
