<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use DiMaria\Auth\AuthService;
use DiMaria\Database;
use DiMaria\Gateways\SnippeGateway;
use DiMaria\Http\BillingApi;
use DiMaria\Http\Request;
use DiMaria\Http\Response;
use DiMaria\Services\LeadService;
use DiMaria\Services\MailService;
use DiMaria\Services\PaymentService;
use DiMaria\Services\RouterService;
use DiMaria\Services\SmsService;
use DiMaria\Services\TenantScope;
use DiMaria\Services\VoucherService;
use DiMaria\Services\AuditService;
use DiMaria\Services\BackupService;
use DiMaria\Services\DemoPurgeService;
use DiMaria\Services\NotificationService;
use DiMaria\Services\PlatformFees;
use DiMaria\Services\SessionExpiryService;
use DiMaria\Services\SiteService;
use DiMaria\Services\WalletService;

$allowOrigin = (string) env('APP_URL', '*');
if ($allowOrigin !== '*') {
    $parts = parse_url($allowOrigin);
    if (!empty($parts['scheme']) && !empty($parts['host'])) {
        $allowOrigin = $parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
// Reflect trusted browser Origin (www + apex) so credentialed calls keep the session.
$reqOrigin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($reqOrigin !== '' && preg_match('#^https?://([a-z0-9.-]+\.)?inviteescard\.com(?::\d+)?$#i', $reqOrigin)) {
    $allowOrigin = $reqOrigin;
} elseif ($reqOrigin !== '' && $allowOrigin !== '*' && strcasecmp($reqOrigin, $allowOrigin) === 0) {
    $allowOrigin = $reqOrigin;
}
header('Access-Control-Allow-Origin: ' . ($allowOrigin === '*' ? '*' : $allowOrigin));
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Api-Token');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Vary: Origin');
if (Request::method() === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = app_strip_base($path);
$path = preg_replace('#^/api#', '', $path) ?: '/';
$path = rtrim($path, '/') ?: '/';

$auth = new AuthService();

try {
    // INVITEES NETWORK billing extensions (sellers, sessions, orders, mobile /m/*)
    if (BillingApi::tryHandle($path, $auth)) {
        exit;
    }

    match (true) {
        $path === '/health' => Response::ok(['service' => 'invitees-network-api', 'time' => date('c')]),

        $path === '/dashboard' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $pdo = Database::pdo();
            $isSuper = ($user['role'] === 'superadmin');
            $tid = $isSuper ? null : TenantScope::id($user);

            $stats = [
                'routers' => 0,
                'routers_online' => 0,
                'routers_offline' => 0,
                'customers' => 0,
                'customers_active' => 0,
                'customers_expired' => 0,
                'vouchers' => 0,
                'vouchers_available' => 0,
                'vouchers_redeemed' => 0,
                'wallet_balance' => 0.0,
                'revenue_today' => 0.0,
                'revenue_month' => 0.0,
                'hotspot_online' => 0,
                'pppoe_online' => 0,
                'static_online' => 0,
                'total_online' => 0,
                'tickets_open' => 0,
                'tenants' => 0,
                'packages' => [],
                'recent_payments' => [],
                'recent_vouchers' => [],
                'routers_list' => [],
            ];

            $monthStart = date('Y-m-01 00:00:00');
            $dayStart = date('Y-m-d 00:00:00');
            $q = function (string $sql, array $p = []) use ($pdo) {
                $s = $pdo->prepare($sql);
                $s->execute($p);
                return $s;
            };

            if ($isSuper) {
                $stats['tenants'] = (int) $pdo->query("SELECT COUNT(*) FROM tenants")->fetchColumn();
                $stats['routers'] = (int) $pdo->query("SELECT COUNT(*) FROM routers")->fetchColumn();
                $stats['routers_online'] = (int) $pdo->query("SELECT COUNT(*) FROM routers WHERE status = 'online'")->fetchColumn();
                $stats['routers_offline'] = (int) $pdo->query("SELECT COUNT(*) FROM routers WHERE status <> 'online'")->fetchColumn();
                $stats['customers'] = (int) $pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn();
                $stats['customers_active'] = (int) $pdo->query("SELECT COUNT(*) FROM customers WHERE status = 'active'")->fetchColumn();
                $stats['customers_expired'] = (int) $pdo->query("SELECT COUNT(*) FROM customers WHERE status = 'expired'")->fetchColumn();
                $stats['vouchers'] = (int) $pdo->query("SELECT COUNT(*) FROM vouchers")->fetchColumn();
                $stats['wallet_balance'] = (float) $pdo->query("SELECT COALESCE(SUM(wallet_balance),0) FROM tenants")->fetchColumn();
                $stats['revenue_today'] = (float) $q(
                    "SELECT COALESCE(SUM(amount_tzs),0) FROM payments WHERE status IN ('paid','success','completed') AND created_at >= ?",
                    [$dayStart]
                )->fetchColumn();
                $stats['revenue_month'] = (float) $q(
                    "SELECT COALESCE(SUM(amount_tzs),0) FROM payments WHERE status IN ('paid','success','completed') AND created_at >= ?",
                    [$monthStart]
                )->fetchColumn();
                $stats['hotspot_online'] = (int) $pdo->query('SELECT COALESCE(SUM(live_sessions),0) FROM routers')->fetchColumn();
                $stats['pppoe_online'] = (int) $pdo->query('SELECT COALESCE(SUM(pppoe_count),0) FROM routers')->fetchColumn();
                $stats['tickets_open'] = (int) $pdo->query("SELECT COUNT(*) FROM tickets WHERE status IN ('open','pending')")->fetchColumn();
                $stats['routers_list'] = $pdo->query(
                    'SELECT id, name, vendor, status, live_sessions, pppoe_count, bandwidth_mbps, last_seen_at, tenant_id
                     FROM routers ORDER BY id DESC LIMIT 40'
                )->fetchAll();
                $stats['recent_payments'] = $pdo->query('SELECT id, amount_tzs, gateway, status, created_at, tenant_id FROM payments ORDER BY id DESC LIMIT 10')->fetchAll();
            } elseif ($tid) {
                $stats['routers'] = (int) $q('SELECT COUNT(*) FROM routers WHERE tenant_id = ?', [$tid])->fetchColumn();
                $stats['routers_online'] = (int) $q("SELECT COUNT(*) FROM routers WHERE tenant_id = ? AND status = 'online'", [$tid])->fetchColumn();
                $stats['routers_offline'] = (int) $q("SELECT COUNT(*) FROM routers WHERE tenant_id = ? AND status <> 'online'", [$tid])->fetchColumn();
                $stats['customers'] = (int) $q('SELECT COUNT(*) FROM customers WHERE tenant_id = ?', [$tid])->fetchColumn();
                $stats['customers_active'] = (int) $q("SELECT COUNT(*) FROM customers WHERE tenant_id = ? AND status = 'active'", [$tid])->fetchColumn();
                $stats['customers_expired'] = (int) $q("SELECT COUNT(*) FROM customers WHERE tenant_id = ? AND status = 'expired'", [$tid])->fetchColumn();
                $stats['vouchers'] = (int) $q('SELECT COUNT(*) FROM vouchers WHERE tenant_id = ?', [$tid])->fetchColumn();
                $stats['vouchers_available'] = (int) $q("SELECT COUNT(*) FROM vouchers WHERE tenant_id = ? AND status = 'available'", [$tid])->fetchColumn();
                $stats['vouchers_redeemed'] = (int) $q("SELECT COUNT(*) FROM vouchers WHERE tenant_id = ? AND status = 'redeemed'", [$tid])->fetchColumn();
                $stats['wallet_balance'] = (float) $q('SELECT COALESCE(wallet_balance,0) FROM tenants WHERE id = ?', [$tid])->fetchColumn();
                $stats['revenue_today'] = (float) $q(
                    "SELECT COALESCE(SUM(amount_tzs),0) FROM payments WHERE tenant_id = ? AND status IN ('paid','success','completed') AND created_at >= ?",
                    [$tid, $dayStart]
                )->fetchColumn();
                $stats['revenue_month'] = (float) $q(
                    "SELECT COALESCE(SUM(amount_tzs),0) FROM payments WHERE tenant_id = ? AND status IN ('paid','success','completed') AND created_at >= ?",
                    [$tid, $monthStart]
                )->fetchColumn();
                $stats['hotspot_online'] = (int) $q('SELECT COALESCE(SUM(live_sessions),0) FROM routers WHERE tenant_id = ?', [$tid])->fetchColumn();
                $stats['pppoe_online'] = (int) $q('SELECT COALESCE(SUM(pppoe_count),0) FROM routers WHERE tenant_id = ?', [$tid])->fetchColumn();
                $stats['tickets_open'] = (int) $q("SELECT COUNT(*) FROM tickets WHERE tenant_id = ? AND status IN ('open','pending')", [$tid])->fetchColumn();
                $stats['packages'] = $q('SELECT id, name, price_tzs, duration_minutes, is_featured FROM packages WHERE tenant_id = ? AND is_active = 1 ORDER BY price_tzs', [$tid])->fetchAll();
                $stats['routers_list'] = $q(
                    'SELECT id, name, vendor, status, live_sessions, pppoe_count, bandwidth_mbps, last_seen_at
                     FROM routers WHERE tenant_id = ? ORDER BY id DESC',
                    [$tid]
                )->fetchAll();
                $stats['recent_payments'] = $q('SELECT id, amount_tzs, gateway, status, created_at FROM payments WHERE tenant_id = ? ORDER BY id DESC LIMIT 10', [$tid])->fetchAll();
                $stats['recent_vouchers'] = $q(
                    'SELECT v.code, v.status, v.created_at, p.name AS package_name, p.price_tzs FROM vouchers v JOIN packages p ON p.id = v.package_id WHERE v.tenant_id = ? ORDER BY v.id DESC LIMIT 10',
                    [$tid]
                )->fetchAll();
            }

            $stats['static_online'] = 0;
            $stats['total_online'] = (int) $stats['hotspot_online'] + (int) $stats['pppoe_online'] + (int) $stats['static_online'];

            Response::ok([
                'user' => $auth->publicUser($user),
                'stats' => $stats,
            ]);
        })(),

        $path === '/auth/register' && Request::method() === 'POST' => (function () use ($auth) {
            $data = Request::json();
            $result = $auth->register($data);
            Response::ok(['data' => $result], 'Registered. Verify OTP sent to phone.');
        })(),

        $path === '/auth/login' && Request::method() === 'POST' => (function () use ($auth) {
            $data = Request::json();
            $role = $data['role'] ?? null;
            if ($role === '') {
                $role = null;
            }
            $result = $auth->login(
                (string) ($data['identifier'] ?? $data['email'] ?? ''),
                (string) ($data['password'] ?? ''),
                $role !== null ? (string) $role : null,
                isset($data['reference_number']) ? (string) $data['reference_number'] : null
            );
            if (!empty($result['needs_otp'])) {
                Response::ok([
                    'needs_otp' => true,
                    'data' => $result,
                ], 'We sent a verification code to your email and phone.');
            }
            Response::ok(['user' => $result], 'Logged in');
        })(),

        $path === '/auth/logout' && Request::method() === 'POST' => (function () use ($auth) {
            $auth->logout();
            Response::ok([], 'Logged out');
        })(),

        $path === '/auth/me' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->currentUser();
            if (!$user) {
                Response::error('Unauthenticated', 401);
            }
            Response::ok(['user' => $auth->publicUser($user)]);
        })(),

        $path === '/auth/otp/verify' && Request::method() === 'POST' => (function () use ($auth) {
            $data = Request::json();
            $result = $auth->verifyOtp(
                (string) ($data['phone'] ?? ''),
                (string) ($data['code'] ?? ''),
                (string) ($data['purpose'] ?? 'signup')
            );
            Response::ok(['data' => $result], !empty($result['user']) ? 'Logged in' : 'OTP verified');
        })(),

        $path === '/auth/otp/resend' && Request::method() === 'POST' => (function () use ($auth) {
            $data = Request::json();
            $result = $auth->resendOtp(
                (string) ($data['phone'] ?? ''),
                (string) ($data['purpose'] ?? 'signup')
            );
            $msg = !empty($result['delivery_ok'])
                ? 'OTP resent.'
                : 'OTP generated but SMS/email delivery failed. Check spam or try again.';
            Response::ok(['data' => $result], $msg);
        })(),

        $path === '/auth/forgot' && Request::method() === 'POST' => (function () use ($auth) {
            $data = Request::json();
            $result = $auth->requestPasswordReset((string) ($data['identifier'] ?? ''));
            Response::ok(['data' => $result], 'If the account exists, an OTP was sent.');
        })(),

        $path === '/auth/reset' && Request::method() === 'POST' => (function () use ($auth) {
            $data = Request::json();
            $auth->resetPassword((string) ($data['password'] ?? ''));
            Response::ok([], 'Password updated');
        })(),

        $path === '/tenants' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin('superadmin');
            $rows = Database::pdo()->query('SELECT * FROM tenants ORDER BY id DESC')->fetchAll();
            Response::ok(['user' => $auth->publicUser($user), 'tenants' => $rows]);
        })(),

        $path === '/admin/purge-demo' && Request::method() === 'POST' => (function () use ($auth) {
            $auth->requireLogin('superadmin');
            $result = (new DemoPurgeService())->run();
            Response::ok($result, 'Demo / seed data removed. Counts now reflect live businesses only.');
        })(),

        $path === '/sites' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $svc = new SiteService();
            if (($user['role'] ?? '') === 'superadmin') {
                $tenantFilter = isset($_GET['tenant_id']) ? (int) $_GET['tenant_id'] : 0;
                $rows = $tenantFilter > 0
                    ? $svc->list($tenantFilter, false)
                    : $svc->list(null, true);
            } else {
                $tid = TenantScope::requireId($user);
                $rows = $svc->list($tid, false);
            }
            Response::ok(['sites' => $rows, 'user' => $auth->publicUser($user)]);
        })(),

        $path === '/sites' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            if (!in_array($user['role'], ['bizowner', 'superadmin', 'manager'], true)) {
                Response::error('Forbidden', 403);
            }
            $data = Request::json();
            $svc = new SiteService();
            if (($user['role'] ?? '') === 'superadmin') {
                $tid = (int) ($data['tenant_id'] ?? 0);
                if ($tid <= 0) {
                    Response::error('tenant_id required for Super Admin', 422);
                }
            } else {
                $tid = TenantScope::requireId($user);
            }
            $site = $svc->create($tid, $data);
            Response::ok(['site' => $site], 'Site created');
        })(),

        $path === '/sites/update' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            if (!in_array($user['role'], ['bizowner', 'superadmin', 'manager'], true)) {
                Response::error('Forbidden', 403);
            }
            $data = Request::json();
            $id = (int) ($data['id'] ?? 0);
            if ($id <= 0) {
                Response::error('id required', 422);
            }
            $svc = new SiteService();
            $platform = ($user['role'] ?? '') === 'superadmin';
            $tid = $platform ? (int) ($data['tenant_id'] ?? 0) : TenantScope::requireId($user);
            if ($platform && $tid <= 0) {
                $existing = $svc->get($id);
                $tid = (int) ($existing['tenant_id'] ?? 0);
            }
            $site = $svc->update($id, $tid, $data, $platform);
            Response::ok(['site' => $site], 'Site updated');
        })(),

        $path === '/sites/delete' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            if (!in_array($user['role'], ['bizowner', 'superadmin', 'manager'], true)) {
                Response::error('Forbidden', 403);
            }
            $data = Request::json();
            $id = (int) ($data['id'] ?? 0);
            if ($id <= 0) {
                Response::error('id required', 422);
            }
            $svc = new SiteService();
            $platform = ($user['role'] ?? '') === 'superadmin';
            $tid = $platform ? 0 : TenantScope::requireId($user);
            if ($platform) {
                $existing = $svc->get($id);
                $tid = (int) ($existing['tenant_id'] ?? 0);
            }
            $svc->delete($id, $tid, $platform);
            Response::ok([], 'Site deleted');
        })(),

        $path === '/admin/agents' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin('superadmin');
            $stmt = Database::pdo()->query(
                "SELECT id, tenant_id, role, full_name, email, phone, reference_number, commission_percent,
                        seller_balance, is_active, is_locked, last_login_at, created_at
                 FROM users
                 WHERE role IN ('installer','reseller','manager')
                 ORDER BY id DESC"
            );
            Response::ok(['user' => $auth->publicUser($user), 'agents' => $stmt->fetchAll()]);
        })(),

        $path === '/fees' && Request::method() === 'GET' => (function () {
            $fees = (new PlatformFees())->all();
            Response::ok($fees);
        })(),

        $path === '/admin/fees' && Request::method() === 'GET' => (function () use ($auth) {
            $auth->requireLogin('superadmin');
            $fees = (new PlatformFees())->all();
            $avg = $fees['service_fee_percent'];
            try {
                $avg = (float) (Database::pdo()->query('SELECT AVG(platform_commission_percent) FROM tenants')->fetchColumn() ?: $avg);
            } catch (\Throwable $e) {
            }
            Response::ok(array_merge($fees, [
                'tenant_avg_service_fee' => round($avg, 2),
            ]));
        })(),

        $path === '/admin/fees' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin('superadmin');
            $data = Request::json();
            $service = array_key_exists('service_fee_percent', $data) ? (float) $data['service_fee_percent'] : null;
            $withdraw = array_key_exists('withdraw_fee_percent', $data) ? (float) $data['withdraw_fee_percent'] : null;
            $withdrawMin = array_key_exists('withdraw_min_tzs', $data) ? (float) $data['withdraw_min_tzs'] : null;
            $payoutMode = array_key_exists('payout_mode', $data) ? (string) $data['payout_mode'] : null;
            $requireOtp = array_key_exists('require_otp_login', $data) ? (bool) $data['require_otp_login'] : null;
            $approvalMin = array_key_exists('withdraw_approval_min_tzs', $data) ? (float) $data['withdraw_approval_min_tzs'] : null;
            $floatAlert = array_key_exists('float_alert_min_tzs', $data) ? (float) $data['float_alert_min_tzs'] : null;
            $tenantPromoEdit = array_key_exists('tenant_promo_edit', $data) ? (bool) $data['tenant_promo_edit'] : null;
            if ($service === null && $withdraw === null && $withdrawMin === null && $payoutMode === null && $requireOtp === null && $approvalMin === null && $floatAlert === null && $tenantPromoEdit === null) {
                Response::error('Provide fee / security / payout settings to update', 422);
            }
            try {
                $fees = (new PlatformFees())->set($service, $withdraw, $withdrawMin, $payoutMode, $requireOtp, $approvalMin, $floatAlert, $tenantPromoEdit);
            } catch (\Throwable $e) {
                Response::error($e->getMessage(), 422);
            }
            (new AuditService())->log('admin.fees.update', (int) $user['id'], null, 'platform_settings', 'fees', $fees);
            Response::ok($fees, 'Platform fees updated everywhere');
        })(),

        $path === '/admin/audit-logs' && Request::method() === 'GET' => (function () use ($auth) {
            $auth->requireLogin('superadmin');
            $limit = (int) ($_GET['limit'] ?? 100);
            $offset = (int) ($_GET['offset'] ?? 0);
            $action = isset($_GET['action']) ? (string) $_GET['action'] : null;
            $rows = (new AuditService())->list($limit, $offset, $action !== '' ? $action : null);
            Response::ok(['logs' => $rows]);
        })(),

        $path === '/admin/backups' && Request::method() === 'GET' => (function () use ($auth) {
            $auth->requireLogin('superadmin');
            Response::ok(['backups' => (new BackupService())->list()]);
        })(),

        $path === '/admin/backups' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin('superadmin');
            try {
                $meta = (new BackupService())->create((int) $user['id']);
            } catch (\Throwable $e) {
                Response::error($e->getMessage(), 500);
            }
            Response::ok(['backup' => $meta], 'Backup created');
        })(),

        $path === '/admin/backups/download' && Request::method() === 'GET' => (function () use ($auth) {
            $auth->requireLogin('superadmin');
            $file = (string) ($_GET['file'] ?? '');
            try {
                $pathFile = (new BackupService())->absolutePath($file);
            } catch (\Throwable $e) {
                Response::error($e->getMessage(), 404);
            }
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . basename($pathFile) . '"');
            header('Content-Length: ' . (string) filesize($pathFile));
            readfile($pathFile);
            exit;
        })(),

        $path === '/auth/2fa' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $fees = (new PlatformFees())->all();
            Response::ok([
                'otp_login_enabled' => !empty($user['otp_login_enabled']) || ($user['role'] ?? '') === 'superadmin',
                'platform_require_otp_login' => (bool) ($fees['require_otp_login'] ?? false),
                'forced' => ($user['role'] ?? '') === 'superadmin' || !empty($fees['require_otp_login']),
            ]);
        })(),

        $path === '/auth/2fa' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            if (($user['role'] ?? '') === 'superadmin') {
                Response::error('Super Admin always uses OTP login.', 422);
            }
            $data = Request::json();
            $enabled = !empty($data['enabled']);
            $updated = $auth->setOtpLoginEnabled((int) $user['id'], $enabled);
            Response::ok(['user' => $updated], $enabled ? 'Two-factor login enabled' : 'Two-factor login disabled');
        })(),

        $path === '/admin/reports' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin('superadmin');
            $pdo = Database::pdo();
            $tenants = (int) $pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn();
            $routers = (int) $pdo->query('SELECT COUNT(*) FROM routers')->fetchColumn();
            $customers = (int) $pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();
            $paymentsMonth = 0.0;
            $paymentsCount = 0;
            try {
                $paymentsMonth = (float) $pdo->query(
                    "SELECT COALESCE(SUM(amount_tzs),0) FROM payments WHERE status IN ('paid','completed') AND created_at >= date('now','start of month')"
                )->fetchColumn();
                $paymentsCount = (int) $pdo->query(
                    "SELECT COUNT(*) FROM payments WHERE status IN ('paid','completed') AND created_at >= date('now','start of month')"
                )->fetchColumn();
            } catch (\Throwable $e) {
                try {
                    $paymentsMonth = (float) $pdo->query(
                        "SELECT COALESCE(SUM(amount_tzs),0) FROM payments WHERE status IN ('paid','completed') AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')"
                    )->fetchColumn();
                    $paymentsCount = (int) $pdo->query(
                        "SELECT COUNT(*) FROM payments WHERE status IN ('paid','completed') AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')"
                    )->fetchColumn();
                } catch (\Throwable $e2) {
                }
            }
            $walletSum = 0.0;
            try {
                $walletSum = (float) $pdo->query('SELECT COALESCE(SUM(wallet_balance),0) FROM tenants')->fetchColumn();
            } catch (\Throwable $e) {
            }
            $ticketsOpen = 0;
            try {
                $ticketsOpen = (int) $pdo->query("SELECT COUNT(*) FROM tickets WHERE status IN ('open','pending','new')")->fetchColumn();
            } catch (\Throwable $e) {
            }
            $fees = (new PlatformFees())->all();
            $serviceFee = (float) $fees['service_fee_percent'];
            $withdrawFee = (float) $fees['withdraw_fee_percent'];
            Response::ok([
                'user' => $auth->publicUser($user),
                'report' => [
                    'tenants' => $tenants,
                    'routers' => $routers,
                    'customers' => $customers,
                    'payments_month_tzs' => $paymentsMonth,
                    'payments_month_count' => $paymentsCount,
                    'estimated_service_fee_month' => round($paymentsMonth * ($serviceFee / 100), 2),
                    'wallet_balance_all' => $walletSum,
                    'tickets_open' => $ticketsOpen,
                    'service_fee_percent' => $serviceFee,
                    'withdraw_fee_percent' => $withdrawFee,
                ],
            ]);
        })(),

        $path === '/routers' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $svc = new RouterService();
            $rows = $user['role'] === 'superadmin'
                ? $svc->listForTenant(null, true)
                : $svc->listForTenant(TenantScope::requireId($user));
            // Never leak plaintext passwords to the browser
            $rows = array_map(static function ($r) {
                unset($r['api_pass_enc']);
                $r['has_credentials'] = !empty($r['host']) && !empty($r['api_user']);
                return $r;
            }, $rows);
            Response::ok(['routers' => $rows]);
        })(),

        $path === '/routers' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            if (!in_array($user['role'], ['bizowner', 'superadmin', 'manager'], true)) {
                Response::error('Forbidden', 403);
            }
            $tid = TenantScope::requireId($user);
            $data = Request::json();
            if (trim((string) ($data['name'] ?? '')) === '') {
                Response::error('name required', 422);
            }
            // Host optional for inventory (e.g. label captured before LAN IP known)
            $svc = new RouterService();
            $router = $svc->create($tid, $data);
            unset($router['api_pass_enc']);
            $health = null;
            if (trim((string) ($router['host'] ?? '')) !== '') {
                $full = $svc->get((int) $router['id']);
                $health = $full ? $svc->pollOne($full) : null;
            }
            Response::ok(['router' => $router, 'health' => $health], 'Router saved');
        })(),

        $path === '/routers/poll' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $svc = new RouterService();
            if ($user['role'] === 'superadmin') {
                $rows = $svc->listForTenant(null, true);
                $out = [];
                foreach ($rows as $r) {
                    if (trim((string) ($r['host'] ?? '')) === '') {
                        continue;
                    }
                    $out[] = $svc->pollOne($r);
                }
                Response::ok(['results' => $out]);
            }
            $tid = TenantScope::requireId($user);
            Response::ok(['results' => $svc->pollTenant($tid)]);
        })(),

        $path === '/routers/provision' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            if (!in_array($user['role'], ['bizowner', 'superadmin', 'manager', 'installer'], true)) {
                Response::error('Forbidden', 403);
            }
            $data = Request::json();
            $routerId = (int) ($data['router_id'] ?? 0);
            $svc = new RouterService();
            $router = $svc->get($routerId);
            if (!$router) {
                Response::error('Router not found', 404);
            }
            if ($user['role'] !== 'superadmin') {
                TenantScope::assertOwns($user, (int) $router['tenant_id']);
            }
            $portal = app_url('pages/portal.html?tenant_id=' . (int) $router['tenant_id']);
            $res = $svc->clientFor($router)->pushHotspotDefaults($portal);
            Response::ok(['data' => $res], $res['ok'] ? 'Provisioned' : 'Provision failed');
        })(),

        $path === '/customers' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $pdo = Database::pdo();
            if ($user['role'] === 'superadmin') {
                $rows = $pdo->query(
                    'SELECT c.*, p.name AS package_name FROM customers c
                     LEFT JOIN packages p ON p.id = c.package_id
                     ORDER BY c.id DESC LIMIT 200'
                )->fetchAll();
            } else {
                $tid = TenantScope::requireId($user);
                $stmt = $pdo->prepare(
                    'SELECT c.*, p.name AS package_name FROM customers c
                     LEFT JOIN packages p ON p.id = c.package_id
                     WHERE c.tenant_id = ?
                     ORDER BY c.id DESC LIMIT 200'
                );
                $stmt->execute([$tid]);
                $rows = $stmt->fetchAll();
            }
            Response::ok(['customers' => $rows]);
        })(),

        $path === '/packages' && Request::method() === 'GET' => (function () use ($auth) {
            $tenantId = Request::input('tenant_id');
            $siteId = (int) (Request::input('site_id') ?? 0);
            $pdo = Database::pdo();
            if ($tenantId) {
                $tid = (int) $tenantId;
            } else {
                $user = $auth->currentUser();
                if (!$user) {
                    $stmt = $pdo->query('SELECT * FROM packages WHERE is_active = 1 ORDER BY price_tzs LIMIT 20');
                    Response::ok(['packages' => $stmt->fetchAll()]);
                }
                $tid = TenantScope::requireId($user);
            }
            if ($siteId > 0) {
                $stmt = $pdo->prepare(
                    'SELECT * FROM packages WHERE tenant_id = ? AND is_active = 1
                     AND (site_id IS NULL OR site_id = ?)
                     ORDER BY price_tzs ASC'
                );
                $stmt->execute([$tid, $siteId]);
            } else {
                $stmt = $pdo->prepare(
                    'SELECT * FROM packages WHERE tenant_id = ? AND is_active = 1 ORDER BY price_tzs ASC'
                );
                $stmt->execute([$tid]);
            }
            Response::ok(['packages' => $stmt->fetchAll()]);
        })(),

        $path === '/vouchers' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $tid = TenantScope::requireId($user);
            $svc = new VoucherService();
            Response::ok(['vouchers' => $svc->list($tid)]);
        })(),

        $path === '/vouchers/generate' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            if (!in_array($user['role'], ['bizowner', 'manager', 'superadmin', 'reseller'], true)) {
                Response::error('Forbidden', 403);
            }
            $tid = TenantScope::requireId($user);
            $data = Request::json();
            $svc = new VoucherService();
            $gen = $svc->generate($tid, (int) ($data['package_id'] ?? 0), (int) ($data['qty'] ?? 1), (int) $user['id']);
            Response::ok(['codes' => $gen['codes'] ?? $gen, 'batch' => $gen['batch'] ?? null], 'Vouchers generated');
        })(),

        $path === '/vouchers/redeem' && Request::method() === 'POST' => (function () {
            $data = Request::json();
            $svc = new VoucherService();
            $result = $svc->redeem(
                (string) ($data['code'] ?? ''),
                isset($data['device']) ? (string) $data['device'] : null,
                isset($data['tenant_id']) ? (int) $data['tenant_id'] : null
            );
            $promoId = (int) ($data['promo_id'] ?? 0);
            if ($promoId > 0) {
                try {
                    (new \DiMaria\Services\PortalPromoService())->trackEvent(
                        (int) ($result['tenant_id'] ?? ($data['tenant_id'] ?? 0)),
                        $promoId,
                        'redeem',
                        isset($data['site_id']) ? (int) $data['site_id'] : null,
                        isset($data['session_key']) ? (string) $data['session_key'] : null
                    );
                } catch (\Throwable $e) {
                }
            }
            Response::ok(['data' => $result], 'Voucher redeemed');
        })(),

        $path === '/wallet' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $fees = (new PlatformFees())->all();
            $svc = new WalletService();
            if (($user['role'] ?? '') === 'superadmin' && empty($user['tenant_id'])) {
                $pdo = Database::pdo();
                $balance = 0.0;
                try {
                    $balance = (float) $pdo->query('SELECT COALESCE(SUM(wallet_balance),0) FROM tenants')->fetchColumn();
                } catch (\Throwable $e) {
                }
                $tx = [];
                try {
                    $tx = $pdo->query('SELECT * FROM wallet_transactions ORDER BY id DESC LIMIT 50')->fetchAll();
                } catch (\Throwable $e) {
                }
                Response::ok([
                    'balance' => $balance,
                    'fee_percent' => (float) $fees['withdraw_fee_percent'],
                    'service_fee_percent' => (float) $fees['service_fee_percent'],
                    'withdraw_min_tzs' => (float) $fees['withdraw_min_tzs'],
                    'payout_mode' => $fees['payout_mode'] ?? 'ledger',
                    'transactions' => $tx,
                    'scope' => 'platform',
                ]);
            }
            $tid = TenantScope::requireId($user);
            Response::ok([
                'balance' => $svc->balance($tid),
                'fee_percent' => (float) $fees['withdraw_fee_percent'],
                'service_fee_percent' => (float) $fees['service_fee_percent'],
                'withdraw_min_tzs' => (float) $fees['withdraw_min_tzs'],
                'payout_mode' => $fees['payout_mode'] ?? 'ledger',
                'transactions' => $svc->history($tid),
                'scope' => 'tenant',
            ]);
        })(),

        $path === '/wallet/withdraw' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            if (!in_array($user['role'], ['bizowner', 'superadmin'], true)) {
                Response::error('Forbidden', 403);
            }
            $data = Request::json();
            $svc = new WalletService();
            if (($user['role'] ?? '') === 'superadmin') {
                $tid = (int) ($data['tenant_id'] ?? 0);
                if ($tid <= 0) {
                    Response::error('Super Admin must pass tenant_id to withdraw for a business wallet.', 422);
                }
            } else {
                $tid = TenantScope::requireId($user);
            }
            try {
                $result = $svc->withdraw(
                    $tid,
                    (float) ($data['amount'] ?? 0),
                    (int) $user['id'],
                    (string) ($data['note'] ?? ''),
                    isset($data['phone']) ? (string) $data['phone'] : null,
                    isset($data['recipient_name']) ? (string) $data['recipient_name'] : ((string) ($user['full_name'] ?? $user['name'] ?? '') ?: null)
                );
            } catch (\Throwable $e) {
                Response::error($e->getMessage(), 422);
            }
            $st = (string) ($result['status'] ?? '');
            $msg = match ($st) {
                'pending_approval' => 'Withdrawal awaiting finance approval',
                'pending' => 'Withdrawal submitted for mobile money payout',
                'completed' => 'Withdrawal paid',
                default => 'Withdrawal recorded',
            };
            Response::ok(['data' => $result], $msg);
        })(),

        $path === '/wallet/pending' && Request::method() === 'GET' => (function () use ($auth) {
            $auth->requireLogin('superadmin');
            Response::ok(['pending' => (new WalletService())->pendingApprovals(100)]);
        })(),

        $path === '/wallet/approve' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin('superadmin');
            $data = Request::json();
            $id = (int) ($data['id'] ?? 0);
            try {
                $res = (new WalletService())->approveWithdraw($id, (int) $user['id']);
            } catch (\Throwable $e) {
                Response::error($e->getMessage(), 422);
            }
            Response::ok(['data' => $res], 'Withdrawal approved');
        })(),

        $path === '/wallet/reject' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin('superadmin');
            $data = Request::json();
            $id = (int) ($data['id'] ?? 0);
            try {
                $res = (new WalletService())->rejectWithdraw($id, (int) $user['id'], (string) ($data['reason'] ?? ''));
            } catch (\Throwable $e) {
                Response::error($e->getMessage(), 422);
            }
            Response::ok(['data' => $res], 'Withdrawal rejected and refunded');
        })(),

        $path === '/notifications' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $limit = (int) ($_GET['limit'] ?? 50);
            $rows = (new NotificationService())->listForUser((int) $user['id'], $limit);
            Response::ok(['notifications' => $rows]);
        })(),

        $path === '/notifications/read' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $data = Request::json();
            (new NotificationService())->markRead((int) $user['id'], isset($data['id']) ? (int) $data['id'] : null);
            Response::ok([], 'Marked read');
        })(),

        $path === '/admin/reconcile' && Request::method() === 'GET' => (function () use ($auth) {
            $auth->requireLogin('superadmin');
            $pdo = Database::pdo();
            $pending = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE status = 'pending'")->fetchColumn();
            $failed = (int) $pdo->query("SELECT COUNT(*) FROM payments WHERE status = 'failed'")->fetchColumn();
            $paidToday = 0.0;
            try {
                $paidToday = (float) $pdo->query(
                    "SELECT COALESCE(SUM(amount_tzs),0) FROM payments WHERE status IN ('paid','completed','success') AND date(created_at) = date('now')"
                )->fetchColumn();
            } catch (\Throwable $e) {
                try {
                    $paidToday = (float) $pdo->query(
                        "SELECT COALESCE(SUM(amount_tzs),0) FROM payments WHERE status IN ('paid','completed','success') AND DATE(created_at) = CURDATE()"
                    )->fetchColumn();
                } catch (\Throwable $e2) {
                }
            }
            $walletPending = (int) $pdo->query(
                "SELECT COUNT(*) FROM wallet_transactions WHERE type = 'withdraw' AND status IN ('pending','pending_approval')"
            )->fetchColumn();
            $snippe = (new SnippeGateway())->balance();
            unset($snippe['raw'], $snippe['topup_url']);
            Response::ok([
                'payments_pending' => $pending,
                'payments_failed' => $failed,
                'paid_today_tzs' => $paidToday,
                'withdrawals_open' => $walletPending,
                'float' => $snippe,
                'pending_approvals' => (new WalletService())->pendingApprovals(20),
            ]);
        })(),

        $path === '/admin/expire-sessions' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin('superadmin');
            $res = (new SessionExpiryService())->run();
            (new AuditService())->log('admin.expire_sessions', (int) $user['id'], null, 'sessions', null, $res);
            Response::ok($res, 'Expiry pass complete');
        })(),

        $path === '/payments/gateways' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $tid = $user['role'] === 'superadmin' ? null : TenantScope::requireId($user);
            $svc = new PaymentService();
            Response::ok(['gateways' => $svc->listGateways($tid)]);
        })(),

        $path === '/payments/charge' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->currentUser();
            $data = Request::json();
            $tid = isset($data['tenant_id']) ? (int) $data['tenant_id'] : ($user ? TenantScope::id($user) : null);
            if (!$tid) {
                Response::error('tenant_id required', 422);
            }
            if ($user) {
                TenantScope::assertOwns($user, $tid);
            }
            $svc = new PaymentService();
            $result = $svc->chargeWithFallback($tid, $data);
            Response::ok(['data' => $result], ($result['status'] ?? '') === 'pending' ? 'Awaiting USSD confirmation' : 'Payment successful');
        })(),

        $path === '/payments/balance' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $snippe = new SnippeGateway();
            $bal = $snippe->balance();
            unset($bal['topup_url'], $bal['raw']);
            $fees = (new PlatformFees())->all();
            $available = (float) ($bal['available'] ?? 0);
            $threshold = (float) ($fees['float_alert_min_tzs'] ?? 50000);
            $bal['float_low'] = $available > 0 && $available < $threshold;
            $bal['float_alert_min_tzs'] = $threshold;
            if (!empty($bal['float_low']) && ($user['role'] ?? '') === 'superadmin') {
                (new AuditService())->log('payments.float.low', (int) $user['id'], null, 'float', (string) $available, [
                    'available' => $available,
                    'threshold' => $threshold,
                ]);
            }
            Response::ok(['payments' => $bal, 'snippe' => $bal]);
        })(),

        $path === '/payments/status' && Request::method() === 'GET' => (function () {
            $reference = trim((string) (Request::input('reference') ?? ''));
            if ($reference === '') {
                Response::error('reference required', 422);
            }
            // Only sync references that already exist in our ledger (portal polling safe).
            $pdo = Database::pdo();
            $stmt = $pdo->prepare('SELECT id, status, tenant_id FROM payments WHERE external_ref = ? LIMIT 1');
            $stmt->execute([$reference]);
            $row = $stmt->fetch();
            if (!$row) {
                Response::error('Unknown payment reference', 404);
            }
            $svc = new PaymentService();
            Response::ok(['data' => $svc->syncReference($reference)]);
        })(),

        $path === '/payments/push' && Request::method() === 'POST' => (function () {
            $data = Request::json();
            $reference = trim((string) ($data['reference'] ?? ''));
            if ($reference === '') {
                Response::error('reference required', 422);
            }
            $pdo = Database::pdo();
            $stmt = $pdo->prepare("SELECT id, status FROM payments WHERE external_ref = ? LIMIT 1");
            $stmt->execute([$reference]);
            $row = $stmt->fetch();
            if (!$row) {
                Response::error('Unknown payment reference', 404);
            }
            if (($row['status'] ?? '') !== 'pending') {
                Response::error('Push only allowed for pending payments', 422);
            }
            $snippe = new SnippeGateway();
            Response::ok(['data' => $snippe->push($reference)]);
        })(),

        $path === '/payments/refund' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            if (!in_array($user['role'], ['superadmin', 'bizowner'], true)) {
                Response::error('Forbidden', 403);
            }
            $data = Request::json();
            $id = (int) ($data['id'] ?? $data['payment_id'] ?? 0);
            $pdo = Database::pdo();
            $stmt = $pdo->prepare('SELECT * FROM payments WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $pay = $stmt->fetch();
            if (!$pay) {
                Response::error('Payment not found', 404);
            }
            if ($user['role'] !== 'superadmin') {
                TenantScope::assertOwns($user, (int) $pay['tenant_id']);
            }
            try {
                $res = (new PaymentService())->refundPayment($id, (string) ($data['reason'] ?? ''), $user);
            } catch (\Throwable $e) {
                Response::error($e->getMessage(), 422);
            }
            Response::ok(['data' => $res], 'Payment refunded');
        })(),

        $path === '/tickets' && Request::method() === 'GET' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $pdo = Database::pdo();
            if ($user['role'] === 'superadmin') {
                $rows = $pdo->query('SELECT * FROM tickets ORDER BY id DESC LIMIT 100')->fetchAll();
            } else {
                $tid = TenantScope::requireId($user);
                $stmt = $pdo->prepare('SELECT * FROM tickets WHERE tenant_id = ? ORDER BY id DESC LIMIT 100');
                $stmt->execute([$tid]);
                $rows = $stmt->fetchAll();
            }
            Response::ok(['tickets' => $rows]);
        })(),

        $path === '/tickets' && Request::method() === 'POST' => (function () use ($auth) {
            $user = $auth->requireLogin();
            $tid = TenantScope::requireId($user);
            $data = Request::json();
            $subject = trim((string) ($data['subject'] ?? ''));
            $body = trim((string) ($data['body'] ?? ''));
            if ($subject === '' || $body === '') {
                Response::error('subject and body required', 422);
            }
            $pdo = Database::pdo();
            $pdo->prepare(
                'INSERT INTO tickets (tenant_id, opened_by, subject, channel, priority, status) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                $tid,
                (int) $user['id'],
                $subject,
                (string) ($data['channel'] ?? 'portal'),
                (string) ($data['priority'] ?? 'normal'),
                'open',
            ]);
            $ticketId = (int) $pdo->lastInsertId();
            $pdo->prepare(
                'INSERT INTO ticket_messages (ticket_id, user_id, body, is_staff) VALUES (?, ?, ?, ?)'
            )->execute([$ticketId, (int) $user['id'], $body, 1]);

            $notifyPhone = (string) ($user['phone'] ?? '');
            $notifyEmail = (string) ($user['email'] ?? '');
            $sms = null;
            $mail = null;
            if ($notifyPhone !== '') {
                $sms = (new SmsService())->send(
                    $notifyPhone,
                    "INVITEES NETWORK: ticket #{$ticketId} created — {$subject}"
                );
            }
            if ($notifyEmail !== '') {
                $mail = (new MailService())->send(
                    $notifyEmail,
                    "Ticket #{$ticketId}: {$subject}",
                    '<p>Your support ticket was created.</p><p><strong>' . htmlspecialchars($subject) . '</strong></p><p>' . nl2br(htmlspecialchars($body)) . '</p>'
                );
            }
            Response::ok([
                'ticket_id' => $ticketId,
                'notifications' => ['sms' => $sms, 'email' => $mail],
            ], 'Ticket created');
        })(),

        $path === '/plans' && Request::method() === 'GET' => (function () {
            $rows = Database::pdo()->query('SELECT * FROM plans WHERE is_active = 1 ORDER BY price_monthly')->fetchAll();
            Response::ok(['plans' => $rows]);
        })(),

        $path === '/contact' && Request::method() === 'POST' => (function () {
            $data = Request::json();
            $name = trim((string) ($data['name'] ?? ''));
            $email = trim((string) ($data['email'] ?? ''));
            $message = trim((string) ($data['message'] ?? ''));
            if ($name === '' || $email === '' || $message === '') {
                Response::error('name, email and message are required', 422);
            }
            $leadId = (new LeadService())->create('contact', $data);
            $mail = new MailService();
            $to = (string) env('SUPPORT_EMAIL', 'info@inviteesnetwork.com');
            $mail->send(
                $to,
                'Contact: ' . (trim((string) ($data['subject'] ?? 'Website enquiry'))),
                '<p><strong>' . htmlspecialchars($name) . '</strong> &lt;' . htmlspecialchars($email) . '&gt;</p>'
                . '<p>' . nl2br(htmlspecialchars($message)) . '</p>',
                $message
            );
            if (!empty($data['phone'])) {
                (new SmsService())->send((string) $data['phone'], 'INVITEES NETWORK: tumepokea ujumbe wako. Tutawasiliana hivi karibuni.');
            }
            Response::ok(['lead_id' => $leadId], 'Message received');
        })(),

        $path === '/partners/apply' && Request::method() === 'POST' => (function () use ($auth) {
            $data = Request::json();
            $name = trim((string) ($data['name'] ?? ''));
            $email = trim((string) ($data['email'] ?? ''));
            $phone = trim((string) ($data['phone'] ?? ''));
            $password = (string) ($data['password'] ?? '');
            if ($name === '' || $email === '' || $phone === '' || strlen($password) < 6) {
                Response::error('name, email, phone and password (min 6) are required', 422);
            }
            if ($password !== (string) ($data['password_confirmation'] ?? $password)) {
                Response::error('Passwords do not match', 422);
            }
            try {
                // Partner applicants register as resellers (not business owners)
                $result = $auth->register([
                    'role' => 'reseller',
                    'full_name' => $name,
                    'email' => $email,
                    'phone' => $phone,
                    'password' => $password,
                    'invite_code' => (string) ($data['invite_code'] ?? $data['tenant_slug'] ?? ''),
                ]);
            } catch (\Throwable $e) {
                Response::error($e->getMessage(), 422);
            }
            try {
                (new LeadService())->create('partner', $data + ['user_id' => $result['user_id'] ?? null]);
            } catch (\Throwable $e) {
                // lead table is optional — never fail signup because of CRM logging
            }
            try {
                (new MailService())->send(
                    $email,
                    'Welcome to INVITEES NETWORK Partners',
                    '<p>Karibu ' . htmlspecialchars($name) . '.</p><p>Verify your phone OTP, then sign in to start earning.</p>'
                );
            } catch (\Throwable $e) {
                // email is best-effort
            }
            Response::ok(['data' => $result], 'Partner application received. Verify OTP sent to your phone.');
        })(),

        $path === '/integrations/status' && Request::method() === 'GET' => (function () use ($auth) {
            $auth->requireLogin('superadmin');
            $sms = new SmsService();
            $mail = new MailService();
            $wa = new \DiMaria\Services\WhatsAppService();
            $offsite = new \DiMaria\Services\OffsiteBackupService();
            $snippe = new SnippeGateway();
            $snippeBal = $snippe->balance();
            $smsConfigured = (bool) array_filter($sms->status(), static fn($p) => !empty($p['configured']));
            $balClean = $snippeBal;
            unset($balClean['topup_url'], $balClean['message'], $balClean['raw']);
            $payments = array_merge(['configured' => $snippe->configured()], $balClean);
            Response::ok([
                'sms' => [
                    'configured' => $smsConfigured,
                    'ok' => $smsConfigured,
                    'sender_id' => (string) env('RODSMS_SENDER_ID', env('SMS_SENDER_ID', 'INVITEES')),
                ],
                'email' => ['configured' => $mail->configured(), 'ok' => $mail->configured()],
                'whatsapp' => [
                    'configured' => $wa->configured(),
                    'ok' => $wa->configured(),
                    'provider' => (string) env('WHATSAPP_PROVIDER', ''),
                ],
                'backups_offsite' => [
                    'configured' => $offsite->enabled(),
                    'ok' => $offsite->enabled(),
                    'mode' => (string) env('BACKUP_OFFSITE', ''),
                ],
                'browser_push' => [
                    'configured' => true,
                    'ok' => true,
                    'note' => 'Dashboards request Notification permission and poll /notifications',
                ],
                'payments' => $payments,
                // Legacy alias for older dashboards (do not surface brand in UI).
                'snippe' => $payments,
                'hosting' => [
                    'configured' => true,
                    'ok' => true,
                ],
            ]);
        })(),

        $path === '/webhooks/snippe' && Request::method() === 'POST' => (function () {
            $payload = Request::json();
            $secret = (string) env('SNIPPE_WEBHOOK_SECRET', '');
            $envName = strtolower((string) env('APP_ENV', 'local'));
            if ($secret === '' && in_array($envName, ['production', 'prod', 'live'], true)) {
                Response::error('Webhook secret required in production', 503);
            }
            if ($secret !== '') {
                $raw = file_get_contents('php://input') ?: '';
                $sigHeader = (string) ($_SERVER['HTTP_X_SNIPPE_SIGNATURE']
                    ?? $_SERVER['HTTP_SNIPPE_SIGNATURE']
                    ?? $_SERVER['HTTP_X_WEBHOOK_SIGNATURE']
                    ?? '');
                $valid = false;
                if ($sigHeader !== '' && hash_equals($secret, $sigHeader)) {
                    $valid = true;
                } elseif ($sigHeader !== '' && str_contains($sigHeader, 't=') && str_contains($sigHeader, 'v1=')) {
                    // Stripe-style: t=<ts>,v1=<hex>
                    $t = null; $v1 = null;
                    foreach (explode(',', $sigHeader) as $part) {
                        [$k, $v] = array_pad(explode('=', trim($part), 2), 2, null);
                        if ($k === 't') { $t = $v; }
                        if ($k === 'v1') { $v1 = $v; }
                    }
                    if ($t && $v1) {
                        $expected = hash_hmac('sha256', $t . '.' . $raw, $secret);
                        $valid = hash_equals($expected, $v1) && abs(time() - (int) $t) < 300;
                    }
                } elseif ($sigHeader !== '') {
                    $expected = hash_hmac('sha256', $raw, $secret);
                    $valid = hash_equals($expected, $sigHeader)
                        || hash_equals($expected, ltrim($sigHeader, 'sha256='));
                }
                // Allow shared-secret header fallback used by some dashboards
                $alt = (string) ($_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? '');
                if (!$valid && $alt !== '' && hash_equals($secret, $alt)) {
                    $valid = true;
                }
                if (!$valid) {
                    Response::error('Invalid webhook signature', 401);
                }
            }
            $svc = new PaymentService();
            $updated = $svc->markSnippeWebhook($payload);
            $logDir = dirname(__DIR__) . '/storage/logs';
            if (!is_dir($logDir)) {
                mkdir($logDir, 0775, true);
            }
            file_put_contents(
                $logDir . '/snippe-webhook.log',
                sprintf("[%s] %s\n", date('c'), json_encode($payload)),
                FILE_APPEND
            );
            Response::ok(['updated' => $updated], 'Webhook received');
        })(),

        default => Response::error('Not found: ' . $path, 404),
    };
} catch (Throwable $e) {
    $status = str_contains(strtolower($e->getMessage()), 'unauthenticated') ? 401
        : (str_contains(strtolower($e->getMessage()), 'forbidden') ? 403 : 400);
    if ((bool) env('APP_DEBUG', false)) {
        Response::error($e->getMessage(), $status, ['trace' => $e->getTraceAsString()]);
    }
    Response::error($e->getMessage(), $status);
}
