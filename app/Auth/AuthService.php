<?php
declare(strict_types=1);

namespace DiMaria\Auth;

use DiMaria\Database;
use DiMaria\Services\MailService;
use DiMaria\Services\OtpService;
use DiMaria\Services\SmsService;
use PDO;
use RuntimeException;

final class AuthService
{
    public const ROLES = ['superadmin', 'bizowner', 'installer', 'reseller', 'manager'];

    private PDO $db;
    private OtpService $otp;
    private SmsService $sms;
    private MailService $mail;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
        try {
            \DiMaria\Services\SchemaMigrator::run($this->db);
        } catch (\Throwable $e) {
        }
        $this->otp = new OtpService($this->db);
        $this->sms = new SmsService();
        $this->mail = new MailService();
    }

    public function currentUser(): ?array
    {
        $id = $_SESSION['user_id'] ?? null;
        if (!$id) {
            return null;
        }
        try {
            $stmt = $this->db->prepare(
                'SELECT id, tenant_id, role, full_name, email, phone, reference_number, is_active, otp_login_enabled
                 FROM users WHERE id = ? LIMIT 1'
            );
            $stmt->execute([(int) $id]);
            $user = $stmt->fetch();
        } catch (\Throwable $e) {
            // Mid-migrate hosts may lack otp_login_enabled — never kill the session for that.
            $stmt = $this->db->prepare(
                'SELECT id, tenant_id, role, full_name, email, phone, reference_number, is_active
                 FROM users WHERE id = ? LIMIT 1'
            );
            $stmt->execute([(int) $id]);
            $user = $stmt->fetch();
            if (is_array($user)) {
                $user['otp_login_enabled'] = ($user['role'] ?? '') === 'superadmin' ? 1 : 0;
            }
        }
        if (!$user || !(int) $user['is_active']) {
            $this->logout();
            return null;
        }
        return $user;
    }

    public function login(string $identifier, string $password, ?string $role = null, ?string $referenceNumber = null): array
    {
        $identifier = trim($identifier);
        if ($role !== null && $role !== '' && !in_array($role, self::ROLES, true)) {
            throw new RuntimeException('Invalid role.');
        }

        $user = $this->findUserByIdentifier($identifier, $role);
        if (!$user || !password_verify($password, $user['password_hash'])) {
            throw new RuntimeException('Invalid credentials. Use your registered email or phone (e.g. 07XXXXXXXX / 255…).');
        }
        if (!(int) $user['is_active']) {
            throw new RuntimeException('Account is inactive.');
        }
        if (!empty($user['is_locked'])) {
            throw new RuntimeException('Account locked: ' . ((string) ($user['lock_reason'] ?? 'Pay outstanding commission.')));
        }

        $role = (string) $user['role'];
        if ($role === 'installer') {
            $ref = strtoupper(trim((string) $referenceNumber));
            // Marketing login can omit ref when the account already has one on file
            if ($ref !== '' && strtoupper((string) $user['reference_number']) !== $ref) {
                throw new RuntimeException('Reference number is invalid.');
            }
            if ($ref === '' && empty($user['reference_number'])) {
                throw new RuntimeException('Reference number is required for Agent login.');
            }
        }

        // 2FA: Super Admin always; others when platform or user flag requires OTP login
        if ($this->needsLoginOtp($user)) {
            return $this->issueLoginOtp($user);
        }

        $this->db->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int) $user['id']]);
        $this->establishSession($user);
        (new \DiMaria\Services\AuditService($this->db))->log(
            'auth.login',
            (int) $user['id'],
            isset($user['tenant_id']) ? (int) $user['tenant_id'] : null,
            'user',
            (string) $user['id'],
            ['role' => $role, 'otp' => false]
        );
        return $this->publicUser($user);
    }

    private function needsLoginOtp(array $user): bool
    {
        if ((string) ($user['role'] ?? '') === 'superadmin') {
            return true;
        }
        if (!empty($user['otp_login_enabled'])) {
            return true;
        }
        try {
            return (new \DiMaria\Services\PlatformFees($this->db))->requireOtpLogin();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return array{needs_otp:bool,phone:string,email:?string,email_hint:?string,phone_hint:string,channels:list<string>,sms_ok:bool,email_ok:bool,otp_demo:?string,role:string} */
    private function issueLoginOtp(array $user): array
    {
        $phone = $this->normalizePhone((string) ($user['phone'] ?? ''));
        $email = trim((string) ($user['email'] ?? '')) ?: null;
        $role = (string) ($user['role'] ?? '');
        if ($phone === '') {
            throw new RuntimeException(
                $role === 'superadmin'
                    ? 'Super Admin account has no phone number for OTP. Run scripts/set_superadmin.php.'
                    : 'Two-factor login requires a phone number on your account.'
            );
        }

        $code = $this->otp->issue($phone, 'login', (int) $user['id']);
        $mins = (int) env('OTP_TTL_MINUTES', 10);
        $tpl = \DiMaria\Services\EmailTemplate::otp(
            'login',
            $code,
            $mins,
            $this->maskPhone($phone),
            $email ? $this->maskEmail($email) : null
        );

        // Send SMS + email together so login OTP is not blocked by slow sequential APIs.
        $bundle = $this->sms->sendOtpWithOptionalEmail($phone, $code, 'login', $email, $tpl);
        $sms = $bundle['sms'] ?? ['ok' => false];
        $smsOk = (bool) ($sms['ok'] ?? false);
        $emailOk = !empty($bundle['email']['ok']);

        if (!$smsOk && !$emailOk) {
            throw new RuntimeException(
                'Could not send login code by SMS or email. Check SMS/email configuration and try again.'
            );
        }

        $_SESSION['pending_login_user_id'] = (int) $user['id'];
        $_SESSION['pending_login_phone'] = $phone;

        $channels = [];
        if ($smsOk) {
            $channels[] = 'sms';
        }
        if ($email && $emailOk) {
            $channels[] = 'email';
        }

        return [
            'needs_otp' => true,
            'role' => $role,
            'phone' => $phone,
            'email' => $email,
            'email_hint' => $email ? $this->maskEmail($email) : null,
            'phone_hint' => $this->maskPhone($phone),
            'channels' => $channels,
            'sms_ok' => $smsOk,
            'email_ok' => $emailOk,
            'otp_demo' => ((bool) env('APP_DEBUG', false) && !$smsOk && !$emailOk)
                ? $code
                : null,
        ];
    }

    public function setOtpLoginEnabled(int $userId, bool $enabled): array
    {
        $this->db->prepare('UPDATE users SET otp_login_enabled = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
            ->execute([$enabled ? 1 : 0, $userId]);
        $stmt = $this->db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        if (!$user) {
            throw new RuntimeException('User not found.');
        }
        (new \DiMaria\Services\AuditService($this->db))->log(
            $enabled ? 'auth.2fa.enable' : 'auth.2fa.disable',
            $userId,
            isset($user['tenant_id']) ? (int) $user['tenant_id'] : null,
            'user',
            (string) $userId
        );
        return $this->publicUser($user);
    }

    public function register(array $data): array
    {
        // Public business signup defaults to bizowner. Partner apply may pass reseller.
        $requested = strtolower(trim((string) ($data['role'] ?? 'bizowner')));
        $role = in_array($requested, ['bizowner', 'reseller'], true) ? $requested : 'bizowner';

        $fullName = trim((string) ($data['full_name'] ?? ''));
        $phone = $this->normalizePhone((string) ($data['phone'] ?? ''));
        $email = trim((string) ($data['email'] ?? '')) ?: null;
        $password = (string) ($data['password'] ?? '');
        $businessName = trim((string) ($data['business_name'] ?? ''));

        if ($fullName === '' || $phone === '' || $email === null || $email === '' || strlen($password) < 6) {
            throw new RuntimeException('Full name, email, phone and password (min 6) are required.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Enter a valid email address.');
        }

        // Read fees BEFORE opening a transaction — PlatformFees may run DDL (MySQL auto-commits).
        $serviceFee = null;
        if ($role === 'bizowner') {
            try {
                $serviceFee = (new \DiMaria\Services\PlatformFees($this->db))->servicePercent();
            } catch (\Throwable $e) {
                $serviceFee = (float) env('PLATFORM_SERVICE_FEE_PERCENT', 2);
            }
        }

        $exists = $this->db->prepare(
            'SELECT id, role, phone_verified_at, tenant_id FROM users
             WHERE phone = ? OR (email IS NOT NULL AND email = ?)
             ORDER BY id ASC LIMIT 1'
        );
        $exists->execute([$phone, $email]);
        $existing = $exists->fetch();
        if ($existing) {
            // Unverified signup can resume (fixes stuck accounts after SMS/DDL failures)
            if (empty($existing['phone_verified_at'])) {
                $userId = (int) $existing['id'];
                $this->db->prepare(
                    'UPDATE users SET full_name = ?, email = ?, phone = ?, password_hash = ?, role = ? WHERE id = ?'
                )->execute([
                    $fullName,
                    $email,
                    $phone,
                    password_hash($password, PASSWORD_DEFAULT),
                    $role,
                    $userId,
                ]);
                return $this->issueSignupOtp($userId, $phone, $role);
            }
            throw new RuntimeException('Phone or email already registered. Sign in instead, or use Forgot password.');
        }

        $this->db->beginTransaction();
        try {
            $tenantId = null;
            if ($role === 'bizowner') {
                $name = $businessName !== '' ? $businessName : ($fullName . ' Hotspot');
                $slug = $this->uniqueSlug($name);
                $stmt = $this->db->prepare(
                    'INSERT INTO tenants (name, slug, plan_code, status, trial_ends_at, customer_limit, router_limit, site_limit, staff_limit)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$name, $slug, 'usage', 'active', null, 200, 1, 1, 2]);
                $tenantId = (int) $this->db->lastInsertId();
                if ($serviceFee !== null) {
                    try {
                        $this->db->prepare('UPDATE tenants SET platform_commission_percent = ? WHERE id = ?')
                            ->execute([$serviceFee, $tenantId]);
                    } catch (\Throwable $e) {
                        // column may still be migrating
                    }
                }
            } elseif ($role === 'reseller') {
                $tenantId = $this->resolveResellerTenant($data);
            }

            $ins = $this->db->prepare(
                'INSERT INTO users (tenant_id, role, full_name, email, phone, password_hash, commission_percent)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $tenantId,
                $role,
                $fullName,
                $email,
                $phone,
                password_hash($password, PASSWORD_DEFAULT),
                (float) ($data['commission_percent'] ?? env('DEFAULT_SELLER_COMMISSION', 10)),
            ]);
            $userId = (int) $this->db->lastInsertId();

            if ($role === 'bizowner' && $tenantId) {
                $this->seedDefaultPackages($tenantId);
                $this->seedDefaultGateways($tenantId);
            }
            if ($role === 'reseller' && $tenantId) {
                try {
                    (new \DiMaria\Services\CommissionService($this->db))->linkSeller(
                        $tenantId,
                        $userId,
                        (float) ($data['commission_percent'] ?? env('DEFAULT_SELLER_COMMISSION', 10))
                    );
                } catch (\Throwable $e) {
                    // link table may be created by migrator on next request
                }
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        // OTP + SMS outside the DB transaction so SMS/network failures never leave a broken txn
        return $this->issueSignupOtp($userId, $phone, $role);
    }

    private function issueSignupOtp(int $userId, string $phone, string $role): array
    {
        $phone = $this->normalizePhone($phone);
        $stmt = $this->db->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $email = trim((string) ($stmt->fetchColumn() ?: '')) ?: null;
        return $this->dispatchOtp($phone, 'signup', $userId, $email) + [
            'user_id' => $userId,
            'role' => $role,
        ];
    }

    /**
     * Re-send OTP for signup / login / reset.
     * @return array{phone:string,phone_hint:string,email_hint:?string,channels:list<string>,sms_ok:bool,email_ok:bool,sms_provider:?string,otp_demo:?string}
     */
    public function resendOtp(string $phone, string $purpose): array
    {
        $purpose = strtolower(trim($purpose));
        if (!in_array($purpose, ['signup', 'login', 'reset'], true)) {
            throw new RuntimeException('Unsupported OTP purpose.');
        }
        $phone = $this->normalizePhone($phone);
        if ($purpose === 'login') {
            $pending = $this->normalizePhone((string) ($_SESSION['pending_login_phone'] ?? ''));
            if ($pending !== '') {
                $phone = $pending;
            }
            $pendingId = (int) ($_SESSION['pending_login_user_id'] ?? 0);
            if ($pendingId <= 0 || $phone === '') {
                throw new RuntimeException('Login session expired. Sign in again.');
            }
            $stmt = $this->db->prepare('SELECT id, email, phone FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$pendingId]);
            $user = $stmt->fetch() ?: null;
            if (!$user) {
                throw new RuntimeException('Login session expired. Sign in again.');
            }
            $email = trim((string) ($user['email'] ?? '')) ?: null;
            return $this->dispatchOtp($phone, 'login', $pendingId, $email);
        }
        if ($purpose === 'reset') {
            $pending = $this->normalizePhone((string) ($_SESSION['pending_reset_phone'] ?? ''));
            if ($pending !== '') {
                $phone = $pending;
            }
            $user = $this->findUserByIdentifier($phone);
            if (!$user) {
                // Do not leak existence
                return [
                    'phone' => $phone,
                    'phone_hint' => $this->maskPhone($phone),
                    'email_hint' => null,
                    'channels' => [],
                    'sms_ok' => false,
                    'email_ok' => false,
                    'sms_provider' => null,
                    'otp_demo' => null,
                ];
            }
            $phone = $this->normalizePhone((string) $user['phone']);
            $_SESSION['pending_reset_phone'] = $phone;
            $email = trim((string) ($user['email'] ?? '')) ?: null;
            return $this->dispatchOtp($phone, 'reset', (int) $user['id'], $email);
        }

        // signup
        if ($phone === '' || str_contains($phone, '*')) {
            throw new RuntimeException('Phone is required to resend OTP.');
        }
        $stmt = $this->db->prepare('SELECT id, email, phone_verified_at FROM users WHERE phone = ? LIMIT 1');
        $stmt->execute([$phone]);
        $user = $stmt->fetch() ?: null;
        if (!$user) {
            throw new RuntimeException('Account not found. Register again.');
        }
        if (!empty($user['phone_verified_at'])) {
            throw new RuntimeException('Phone already verified. Sign in instead.');
        }
        $email = trim((string) ($user['email'] ?? '')) ?: null;
        return $this->dispatchOtp($phone, 'signup', (int) $user['id'], $email);
    }

    /**
     * @return array{phone:string,phone_hint:string,email_hint:?string,channels:list<string>,sms_ok:bool,email_ok:bool,sms_provider:?string,otp_demo:?string,delivery_ok:bool}
     */
    private function dispatchOtp(string $phone, string $purpose, int $userId, ?string $email): array
    {
        $phone = $this->normalizePhone($phone);
        $code = $this->otp->issue($phone, $purpose, $userId);
        $mins = (int) env('OTP_TTL_MINUTES', 10);
        $tpl = \DiMaria\Services\EmailTemplate::otp(
            $purpose,
            $code,
            $mins,
            $this->maskPhone($phone),
            $email ? $this->maskEmail($email) : null
        );
        // Signup: email first, SMS only if email fails. Login/reset: both channels.
        $mode = $purpose === 'signup' ? 'email_first' : 'parallel';
        $bundle = $this->sms->sendOtpWithOptionalEmail($phone, $code, $purpose, $email, $tpl, $mode);
        $sms = $bundle['sms'] ?? ['ok' => false];
        $smsOk = !empty($sms['ok']) && empty($sms['dry_run']);
        $emailOk = !empty($bundle['email']['ok']);
        $smsSkipped = !empty($sms['skipped']);
        return [
            'phone' => $phone,
            'phone_hint' => $this->maskPhone($phone),
            'email_hint' => $email ? $this->maskEmail($email) : null,
            'channels' => array_values(array_filter([
                $emailOk ? 'email' : null,
                $smsOk ? 'sms' : null,
            ])),
            'sms_provider' => $sms['provider'] ?? null,
            'sms_ok' => $smsOk,
            'sms_skipped' => $smsSkipped,
            'email_ok' => $emailOk,
            'delivery_ok' => $smsOk || $emailOk,
            'otp_demo' => ((bool) env('APP_DEBUG', false) && !$smsOk && !$emailOk) ? $code : null,
        ];
    }

    public function verifyOtp(string $phone, string $code, string $purpose): array
    {
        $phone = $this->normalizePhone($phone);
        // Prefer the phone stored at OTP issue time (never trust masked UI hints).
        if ($purpose === 'login') {
            $pendingPhone = $this->normalizePhone((string) ($_SESSION['pending_login_phone'] ?? ''));
            if ($pendingPhone !== '') {
                $phone = $pendingPhone;
            }
        } elseif ($purpose === 'reset') {
            $pendingPhone = $this->normalizePhone((string) ($_SESSION['pending_reset_phone'] ?? ''));
            if ($pendingPhone !== '') {
                $phone = $pendingPhone;
            }
        }
        if ($phone === '' || str_contains($phone, '*')) {
            throw new RuntimeException('Login session expired. Sign in again.');
        }

        $ok = $this->otp->verify($phone, $code, $purpose);
        if (!$ok) {
            throw new RuntimeException('Invalid or expired OTP.');
        }

        if ($purpose === 'signup') {
            $stmt = $this->db->prepare('SELECT * FROM users WHERE phone = ? LIMIT 1');
            $stmt->execute([$phone]);
            $user = $stmt->fetch();
            if ($user) {
                $this->db->prepare('UPDATE users SET phone_verified_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int) $user['id']]);
            }
            return ['next' => 'login', 'phone' => $phone];
        }

        if ($purpose === 'login') {
            $pendingId = (int) ($_SESSION['pending_login_user_id'] ?? 0);
            $user = null;
            if ($pendingId > 0) {
                $stmt = $this->db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
                $stmt->execute([$pendingId]);
                $user = $stmt->fetch() ?: null;
            }
            if (!$user) {
                $stmt = $this->db->prepare('SELECT * FROM users WHERE phone = ? LIMIT 1');
                $stmt->execute([$phone]);
                $user = $stmt->fetch() ?: null;
            }
            if (!$user || $this->normalizePhone((string) ($user['phone'] ?? '')) !== $phone) {
                throw new RuntimeException('Login session expired. Sign in again.');
            }
            $this->db->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int) $user['id']]);
            unset($_SESSION['pending_login_user_id'], $_SESSION['pending_login_phone']);
            $this->establishSession($user);
            (new \DiMaria\Services\AuditService($this->db))->log(
                'auth.login',
                (int) $user['id'],
                isset($user['tenant_id']) ? (int) $user['tenant_id'] : null,
                'user',
                (string) $user['id'],
                ['role' => $user['role'], 'otp' => true]
            );
            return ['next' => 'dashboard', 'user' => $this->publicUser($user)];
        }

        $_SESSION['reset_phone'] = $phone;
        $_SESSION['reset_ok'] = true;
        return ['next' => 'reset', 'phone' => $phone];
    }

    public function requestPasswordReset(string $identifier): array
    {
        $user = $this->findUserByIdentifier($identifier);
        if (!$user) {
            // Do not leak existence
            return ['phone' => $identifier];
        }
        $phone = $this->normalizePhone((string) $user['phone']);
        $email = trim((string) ($user['email'] ?? '')) ?: null;
        $code = $this->otp->issue($phone, 'reset', (int) $user['id']);
        $mins = (int) env('OTP_TTL_MINUTES', 10);
        $tpl = \DiMaria\Services\EmailTemplate::otp('reset', $code, $mins, $this->maskPhone($phone), $email ? $this->maskEmail($email) : null);
        $_SESSION['pending_reset_phone'] = $phone;
        $bundle = $this->sms->sendOtpWithOptionalEmail($phone, $code, 'reset', $email, $tpl);
        $sms = $bundle['sms'] ?? ['ok' => false];
        return [
            'phone' => $phone,
            'phone_hint' => $this->maskPhone($phone),
            'email_hint' => $email ? $this->maskEmail($email) : null,
            'channels' => array_values(array_filter([
                !empty($sms['ok']) ? 'sms' : null,
                !empty($bundle['email']['ok']) ? 'email' : null,
            ])),
            'sms_provider' => $sms['provider'] ?? null,
            'sms_ok' => (bool) ($sms['ok'] ?? false),
            'email_ok' => !empty($bundle['email']['ok']),
            'otp_demo' => ((bool) env('APP_DEBUG', false) && empty($sms['ok']) && empty($bundle['email']['ok']))
                ? $code
                : null,
        ];
    }

    public function resetPassword(string $password): void
    {
        if (empty($_SESSION['reset_ok']) || empty($_SESSION['reset_phone'])) {
            throw new RuntimeException('Password reset not authorized. Verify OTP first.');
        }
        if (strlen($password) < 6) {
            throw new RuntimeException('Password must be at least 6 characters.');
        }
        $phone = (string) $_SESSION['reset_phone'];
        $this->db->prepare('UPDATE users SET password_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE phone = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $phone]);
        unset($_SESSION['reset_ok'], $_SESSION['reset_phone']);
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool) $p['secure'], (bool) $p['httponly']);
        }
        session_destroy();
    }

    public function requireLogin(?string $role = null): array
    {
        $user = $this->currentUser();
        if (!$user) {
            throw new RuntimeException('Unauthenticated.');
        }
        if ($role && $user['role'] !== $role) {
            throw new RuntimeException('Forbidden for this role.');
        }
        return $user;
    }

    public function publicUser(array $user): array
    {
        $initials = '';
        foreach (preg_split('/\s+/', trim((string) $user['full_name'])) as $part) {
            if ($part !== '') {
                $initials .= mb_strtoupper(mb_substr($part, 0, 1));
            }
            if (strlen($initials) >= 2) {
                break;
            }
        }
        return [
            'id' => (int) $user['id'],
            'tenant_id' => $user['tenant_id'] !== null ? (int) $user['tenant_id'] : null,
            'role' => $user['role'],
            'name' => $user['full_name'],
            'email' => $user['email'],
            'phone' => $user['phone'],
            'reference_number' => $user['reference_number'] ?? null,
            'otp_login_enabled' => !empty($user['otp_login_enabled']) || ($user['role'] ?? '') === 'superadmin',
            'initials' => $initials ?: 'IN',
            'who' => match ($user['role']) {
                'superadmin' => 'Super Admin',
                'bizowner' => 'Owner',
                'installer' => 'Agent',
                'reseller' => 'Reseller',
                'manager' => 'Manager',
                default => 'User',
            },
        ];
    }

    private function establishSession(array $user): void
    {
        // Prefer soft regenerate — delete_old=true can drop the cookie on some LiteSpeed hosts.
        try {
            session_regenerate_id(false);
        } catch (\Throwable $e) {
            // keep current id
        }
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['tenant_id'] = $user['tenant_id'] !== null ? (int) $user['tenant_id'] : null;
        $_SESSION['name'] = $user['full_name'];
        $_SESSION['login_at'] = time();
    }

    private function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[\s\-()]/', '', $phone) ?? '';
        if (str_starts_with($phone, '+')) {
            $phone = ltrim($phone, '+');
        }
        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            return '255' . substr($phone, 1);
        }
        if (str_starts_with($phone, '255') === false && preg_match('/^\d{9}$/', $phone)) {
            return '255' . $phone;
        }
        return $phone;
    }

    private function findUserByIdentifier(string $identifier, ?string $role = null): ?array
    {
        $raw = trim($identifier);
        $email = strtolower($raw);
        $phone = $this->normalizePhone($raw);
        $candidates = array_values(array_unique(array_filter([$raw, $email, $phone])));

        foreach ($candidates as $cand) {
            if ($role) {
                $stmt = $this->db->prepare(
                    'SELECT * FROM users WHERE role = ? AND (LOWER(email) = LOWER(?) OR phone = ?) LIMIT 1'
                );
                $stmt->execute([$role, $cand, $this->normalizePhone($cand)]);
            } else {
                $stmt = $this->db->prepare(
                    'SELECT * FROM users WHERE LOWER(email) = LOWER(?) OR phone = ? ORDER BY id ASC LIMIT 1'
                );
                $stmt->execute([$cand, $this->normalizePhone($cand)]);
            }
            $user = $stmt->fetch();
            if ($user) {
                return $user;
            }
        }
        return null;
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return '***';
        }
        $name = $parts[0];
        $keep = max(1, min(2, strlen($name)));
        return substr($name, 0, $keep) . '***@' . $parts[1];
    }

    private function maskPhone(string $phone): string
    {
        $phone = $this->normalizePhone($phone);
        if (strlen($phone) < 4) {
            return '****';
        }
        return str_repeat('*', max(0, strlen($phone) - 4)) . substr($phone, -4);
    }

    /** Resolve tenant for reseller signup (invite / slug / DEFAULT_TENANT_ID / first active). */
    private function resolveResellerTenant(array $data): ?int
    {
        $invite = trim((string) ($data['invite_code'] ?? $data['tenant_slug'] ?? $data['tenant_id'] ?? ''));
        if ($invite !== '') {
            if (ctype_digit($invite)) {
                $stmt = $this->db->prepare("SELECT id FROM tenants WHERE id = ? AND status = 'active' LIMIT 1");
                $stmt->execute([(int) $invite]);
                $id = $stmt->fetchColumn();
                if ($id) {
                    return (int) $id;
                }
            }
            $stmt = $this->db->prepare("SELECT id FROM tenants WHERE slug = ? AND status IN ('active','trial') LIMIT 1");
            $stmt->execute([strtolower($invite)]);
            $id = $stmt->fetchColumn();
            if ($id) {
                return (int) $id;
            }
        }
        $default = (int) env('DEFAULT_TENANT_ID', 0);
        if ($default > 0) {
            $stmt = $this->db->prepare('SELECT id FROM tenants WHERE id = ? LIMIT 1');
            $stmt->execute([$default]);
            if ($stmt->fetchColumn()) {
                return $default;
            }
        }
        // Auto-link when only one hotspot exists (solo operator)
        $one = $this->db->query("SELECT id FROM tenants WHERE status = 'active' ORDER BY id ASC LIMIT 2")->fetchAll();
        if (count($one) === 1) {
            return (int) $one[0]['id'];
        }
        $first = $this->db->query("SELECT id FROM tenants WHERE status = 'active' ORDER BY id ASC LIMIT 1")->fetchColumn();
        return $first ? (int) $first : null;
    }

    private function uniqueSlug(string $name): string
    {
        $base = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name) ?? 'tenant');
        $base = trim($base, '-') ?: 'tenant';
        $slug = $base;
        $i = 1;
        $stmt = $this->db->prepare('SELECT id FROM tenants WHERE slug = ? LIMIT 1');
        while (true) {
            $stmt->execute([$slug]);
            if (!$stmt->fetch()) {
                return $slug;
            }
            $slug = $base . '-' . $i++;
        }
    }

    private function seedDefaultPackages(int $tenantId): void
    {
        $pkgs = [
            ['Saa 1', 1000, 60, 0],
            ['Saa 3', 2000, 180, 1],
            ['Siku 1', 3000, 1440, 0],
            ['Siku 7', 10000, 10080, 0],
            ['Siku 30', 30000, 43200, 0],
        ];
        $stmt = $this->db->prepare(
            'INSERT INTO packages (tenant_id, name, price_tzs, duration_minutes, is_featured) VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($pkgs as $p) {
            $stmt->execute([$tenantId, $p[0], $p[1], $p[2], $p[3]]);
        }
    }

    private function seedDefaultGateways(int $tenantId): void
    {
        $gateways = [
            ['selcom', 1, 1, 1],
            ['clickpesa', 0, 0, 2],
            ['azampay', 0, 0, 3],
            ['pesapal', 0, 0, 4],
        ];
        $stmt = $this->db->prepare(
            'INSERT INTO payment_gateways (tenant_id, code, is_enabled, is_primary, fallback_order) VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($gateways as $g) {
            $stmt->execute([$tenantId, $g[0], $g[1], $g[2], $g[3]]);
        }
    }
}
