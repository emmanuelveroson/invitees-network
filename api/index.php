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
use DiMaria\Services\PlatformFees;
use DiMaria\Services\WalletService;

$allowOrigin = (string) env('APP_URL', '*');
if ($allowOrigin !== '*') {
    $parts = parse_url($allowOrigin);
    if (!empty($parts['scheme']) && !empty($parts['host'])) {
        $allowOrigin = $parts['scheme'] . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
header('Access-Control-Allow-Origin: ' . ($allowOrigin === '*' ? '*' : $allowOrigin));
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Api-Token');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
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
                'customers' => 0,
                'customers_active' => 0,
                'vouchers' => 0,
                'vouchers_available' => 0,
                'vouchers_redeemed' => 0,
                'wallet_balance' => 0.0,
                'revenue_month' => 0.0,
                'tickets_open' => 0,
                'tenants' => 0,
                'packages' => [],
                'recent_payments' => [],
                'recent_vouchers' => [],
                'routers_list' => [],
            ];

            $monthStart = date('Y-m-01 00:00:00');
            $q = function (string $sql, array $p = []) use ($pdo) {
                $s = $pdo->prepare($sql);
                $s->execute($p);
                return $s;
            };

            if ($isSuper) {
                $stats['tenants'] = (int) $pdo->query("SELECT COUNT(*) FROM tenants")->fetchColumn();
                $stats['routers'] = (int) $pdo->query("SELECT COUNT(*) FROM routers")->fetchColumn();
                $stats['routers_online'] = (int) $pdo->query("SELECT COUNT(*) FROM routers WHERE status = 'online'")->fetchColumn();
                $stats['customers'] = (int) $pdo->query("SELECT COUNT(*) FROM customers")->fetchColumn();
                $stats['customers_active'] = (int) $pdo->query("SELECT COUNT(*) FROM customers WHERE status = 'active'")->fetchColumn();
                $stats['vouchers'] = (int) $pdo->query("SELECT COUNT(*) FROM vouchers")->fetchColumn();
                $stats['wallet_balance'] = (float) $pdo->query("SELECT COALESCE(SUM(wallet_balance),0) FROM tenants")->fetchColumn();
                $stats['revenue_month'] = (float) $q(
                    "SELECT COALESCE(SUM(amount_tzs),0) FROM payments WHERE status IN ('paid','success','completed') AND created_at >= ?",
                    [$monthStart]
                )->fetchColumn();
                $stats['tickets_open'] = (int) $pdo->query("SELECT COUNT(*) FROM tickets WHERE status IN ('open','pending')")->fetchColumn();
                $stats['routers_list'] = $pdo->query('SELECT id, name, status, live_sessions, bandwidth_mbps, last_seen_at, tenant_id FROM routers ORDER BY id DESC LIMIT 20')->fetchAll();
                $stats['recent_payments'] = $pdo->query('SELECT id, amount_tzs, gateway, status, created_at, tenant_id FROM payments ORDER BY id DESC LIMIT 10')->fetchAll();
            } elseif ($tid) {
                $stats['routers'] = (int) $q('SELECT COUNT(*) FROM routers WHERE tenant_id = ?', [$tid])->fetchColumn();
                $stats['routers_online'] = (int) $q("SELECT COUNT(*) FROM routers WHERE tenant_id = ? AND status = 'online'", [$tid])->fetchColumn();
                $stats['customers'] = (int) $q('SELECT COUNT(*) FROM customers WHERE tenant_id = ?', [$tid])->fetchColumn();
                $stats['customers_active'] = (int) $q("SELECT COUNT(*) FROM customers WHERE tenant_id = ? AND status = 'active'", [$tid])->fetchColumn();
                $stats['vouchers'] = (int) $q('SELECT COUNT(*) FROM vouchers WHERE tenant_id = ?', [$tid])->fetchColumn();
                $stats['vouchers_available'] = (int) $q("SELECT COUNT(*) FROM vouchers WHERE tenant_id = ? AND status = 'available'", [$tid])->fetchColumn();
                $stats['vouchers_redeemed'] = (int) $q("SELECT COUNT(*) FROM vouchers WHERE tenant_id = ? AND status = 'redeemed'", [$tid])->fetchColumn();
                $stats['wallet_balance'] = (float) $q('SELECT COALESCE(wallet_balance,0) FROM tenants WHERE id = ?', [$tid])->fetchColumn();
                $stats['revenue_month'] = (float) $q(
                    "SELECT COALESCE(SUM(amount_tzs),0) FROM payments WHERE tenant_id = ? AND status IN ('paid','success','completed') AND created_at >= ?",
                    [$tid, $monthStart]
                )->fetchColumn();
                $stats['tickets_open'] = (int) $q("SELECT COUNT(*) FROM tickets WHERE tenant_id = ? AND status IN ('open','pending')", [$tid])->fetchColumn();
                $stats['packages'] = $q('SELECT id, name, price_tzs, duration_minutes, is_featured FROM packages WHERE tenant_id = ? AND is_active = 1 ORDER BY price_tzs', [$tid])->fetchAll();
                $stats['routers_list'] = $q('SELECT id, name, status, live_sessions, bandwidth_mbps, last_seen_at FROM routers WHERE tenant_id = ? ORDER BY id DESC', [$tid])->fetchAll();
                $stats['recent_payments'] = $q('SELECT id, amount_tzs, gateway, status, created_at FROM payments WHERE tenant_id = ? ORDER BY id DESC LIMIT 10', [$tid])->fetchAll();
                $stats['recent_vouchers'] = $q(
                    'SELECT v.code, v.status, v.created_at, p.name AS package_name, p.price_tzs FROM vouchers v JOIN packages p ON p.id = v.package_id WHERE v.tenant_id = ? ORDER BY v.id DESC LIMIT 10',
                    [$tid]
                )->fetchAll();
            }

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
            $user = $auth->login(
                (string) ($data['identifier'] ?? $data['email'] ?? ''),
                (string) ($data['password'] ?? ''),
                $role !== null ? (string) $role : null,
                isset($data['reference_number']) ? (string) $data['reference_number'] : null
            );
            Response::ok(['user' => $user], 'Logged in');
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
            Response::ok(['data' => $result], 'OTP verified');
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
            $auth->requireLogin('superadmin');
            $data = Request::json();
            $service = array_key_exists('service_fee_percent', $data) ? (float) $data['service_fee_percent'] : null;
            $withdraw = array_key_exists('withdraw_fee_percent', $data) ? (float) $data['withdraw_fee_percent'] : null;
            $withdrawMin = array_key_exists('withdraw_min_tzs', $data) ? (float) $data['withdraw_min_tzs'] : null;
            if ($service === null && $withdraw === null && $withdrawMin === null) {
                Response::error('Provide service_fee_percent, withdraw_fee_percent and/or withdraw_min_tzs', 422);
            }
            try {
                $fees = (new PlatformFees())->set($service, $withdraw, $withdrawMin);
            } catch (\Throwable $e) {
                Response::error($e->getMessage(), 422);
            }
            Response::ok($fees, 'Platform fees updated everywhere');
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
            if (trim((string) ($data['name'] ?? '')) === '' || trim((string) ($data['host'] ?? '')) === '') {
                Response::error('name and host required', 422);
            }
            $svc = new RouterService();
            $router = $svc->create($tid, $data);
            unset($router['api_pass_enc']);
            // Probe immediately
            $full = $svc->get((int) $router['id']);
            $health = $full ? $svc->pollOne($full) : null;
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
            $pdo = Database::pdo();
            if ($tenantId) {
                $stmt = $pdo->prepare('SELECT * FROM packages WHERE tenant_id = ? AND is_active = 1 ORDER BY price_tzs');
                $stmt->execute([(int) $tenantId]);
            } else {
                $user = $auth->currentUser();
                if (!$user) {
                    // public portal fallback: first active tenant packages
                    $stmt = $pdo->query('SELECT * FROM packages WHERE is_active = 1 ORDER BY price_tzs LIMIT 20');
                    Response::ok(['packages' => $stmt->fetchAll()]);
                }
                $tid = TenantScope::requireId($user);
                $stmt = $pdo->prepare('SELECT * FROM packages WHERE tenant_id = ? AND is_active = 1 ORDER BY price_tzs');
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
            $result = $svc->withdraw($tid, (float) ($data['amount'] ?? 0), (int) $user['id'], (string) ($data['note'] ?? ''));
            Response::ok(['data' => $result], 'Withdrawal recorded');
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
            $auth->requireLogin();
            $snippe = new SnippeGateway();
            Response::ok(['snippe' => $snippe->balance()]);
        })(),

        $path === '/payments/status' && Request::method() === 'GET' => (function () {
            $reference = trim((string) (Request::input('reference') ?? ''));
            if ($reference === '') {
                Response::error('reference required', 422);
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
            $snippe = new SnippeGateway();
            Response::ok(['data' => $snippe->push($reference)]);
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
            $snippe = new SnippeGateway();
            $snippeBal = $snippe->balance();
            Response::ok([
                'sms' => [
                    'sender_id' => (string) env('RODSMS_SENDER_ID', env('SMS_SENDER_ID', 'INVITEES')),
                    'providers' => $sms->status(),
                ],
                'email' => ['provider' => 'resend', 'configured' => $mail->configured()],
                'snippe' => array_merge(['configured' => $snippe->configured()], $snippeBal),
                'hosting' => [
                    'provider' => 'rodlinehost',
                    'portal' => 'https://rodlinehost.com/login',
                    'docs_note' => 'Deploy under https://inviteescard.com/wifi on RodLine (see deploy/INVITEESCARD_WIFI_PATH.md).',
                ],
            ]);
        })(),

        $path === '/webhooks/snippe' && Request::method() === 'POST' => (function () {
            $payload = Request::json();
            $secret = (string) env('SNIPPE_WEBHOOK_SECRET', '');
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
