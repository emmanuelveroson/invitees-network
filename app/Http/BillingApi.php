<?php
declare(strict_types=1);

namespace DiMaria\Http;

use DiMaria\Auth\AuthService;
use DiMaria\Database;
use DiMaria\Services\ApiTokenService;
use DiMaria\Services\CommissionService;
use DiMaria\Services\OmadaRadiusService;
use DiMaria\Services\PackageService;
use DiMaria\Services\PaymentService;
use DiMaria\Services\PortalSettingsService;
use DiMaria\Services\RouterService;
use DiMaria\Services\SessionService;
use DiMaria\Services\TenantScope;
use DiMaria\Services\VoucherService;
use RuntimeException;

/** INVITEES NETWORK billing extensions (sellers, sessions, orders, mobile API). */
final class BillingApi
{
    /** @return bool true if handled */
    public static function tryHandle(string $path, AuthService $auth): bool
    {
        $method = Request::method();

        // ---- Mobile / seller token API (api.php parity under /m/*) ----
        if (str_starts_with($path, '/m/')) {
            self::mobile($path, $method, $auth);
            return true;
        }

        try {
            return match (true) {
                $path === '/portal/settings' && $method === 'GET' => self::portalGet($auth),
                $path === '/portal/settings' && $method === 'POST' => self::portalSave($auth),
                $path === '/packages' && $method === 'POST' => self::packageSave($auth),
                $path === '/packages/delete' && $method === 'POST' => self::packageDelete($auth),
                $path === '/sessions' && $method === 'GET' => self::sessions($auth),
                $path === '/sessions/disconnect' && $method === 'POST' => self::sessionDisconnect($auth),
                $path === '/sessions/adjust' && $method === 'POST' => self::sessionAdjust($auth),
                $path === '/sessions/block' && $method === 'POST' => self::sessionBlock($auth),
                $path === '/sessions/unblock' && $method === 'POST' => self::sessionUnblock($auth),
                $path === '/sessions/blocked' && $method === 'GET' => self::sessionBlocked($auth),
                $path === '/sessions/adjustments' && $method === 'GET' => self::sessionAdjustments($auth),
                $path === '/payments/orders' && $method === 'GET' => self::orders($auth),
                $path === '/payments/orders/manage' && $method === 'POST' => self::ordersManage($auth),
                $path === '/payments/gateways' && $method === 'POST' => self::gatewaysSave($auth),
                $path === '/vouchers/batches' && $method === 'GET' => self::voucherBatches($auth),
                $path === '/vouchers/print' && $method === 'GET' => self::voucherPrint($auth),
                $path === '/vouchers/status' && $method === 'POST' => self::voucherStatus($auth),
                $path === '/sellers' && $method === 'GET' => self::sellers($auth),
                $path === '/sellers/link' && $method === 'POST' => self::sellersLink($auth),
                $path === '/sellers/lock' && $method === 'POST' => self::sellersLock($auth),
                $path === '/sellers/unlock' && $method === 'POST' => self::sellersUnlock($auth),
                $path === '/commission' && $method === 'GET' => self::commissionMe($auth),
                $path === '/commission/pay' && $method === 'POST' => self::commissionPay($auth),
                $path === '/routers/health' && $method === 'GET' => self::routerHealth($auth),
                $path === '/routers/setup' && $method === 'GET' => self::routerSetup($auth),
                default => false,
            };
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'account_locked') {
                Response::error('Account locked — pay commission', 423);
            }
            throw $e;
        }
    }

    private static function portalGet(AuthService $auth): bool
    {
        $tenantId = (int) (Request::input('tenant_id') ?? 0);
        $user = $auth->currentUser();
        if (!$tenantId && $user) {
            $tenantId = (int) (TenantScope::id($user) ?: 0);
        }
        if (!$tenantId) {
            Response::error('tenant_id required', 422);
        }
        Response::ok(['settings' => (new PortalSettingsService())->get($tenantId)]);
        return true;
    }

    private static function portalSave(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'manager', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        $tid = TenantScope::requireId($user);
        $row = (new PortalSettingsService())->save($tid, Request::json());
        Response::ok(['settings' => $row], 'Saved');
        return true;
    }

    private static function packageSave(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'manager', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        $pkg = (new PackageService())->save(TenantScope::requireId($user), Request::json());
        Response::ok(['package' => $pkg], 'Package saved');
        return true;
    }

    private static function packageDelete(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'manager', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        (new PackageService())->delete(TenantScope::requireId($user), (int) (Request::json()['id'] ?? 0));
        Response::ok([], 'Package deactivated');
        return true;
    }

    private static function sessions(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        Response::ok(['sessions' => (new SessionService())->listLive(TenantScope::requireId($user))]);
        return true;
    }

    private static function sessionDisconnect(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        $data = Request::json();
        $res = (new SessionService())->disconnect(TenantScope::requireId($user), (int) ($data['customer_id'] ?? 0), (int) $user['id']);
        Response::ok(['data' => $res], 'Disconnected');
        return true;
    }

    private static function sessionAdjust(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        $data = Request::json();
        $res = (new SessionService())->adjustMinutes(
            TenantScope::requireId($user),
            (int) ($data['customer_id'] ?? 0),
            (int) ($data['minutes'] ?? 0),
            (string) ($data['reason'] ?? ''),
            (int) $user['id']
        );
        Response::ok(['data' => $res], 'Adjusted');
        return true;
    }

    private static function sessionBlock(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        $data = Request::json();
        $res = (new SessionService())->blockMac(TenantScope::requireId($user), (string) ($data['mac'] ?? ''), (string) ($data['reason'] ?? ''), (int) $user['id']);
        Response::ok(['data' => $res], 'Blocked');
        return true;
    }

    private static function sessionUnblock(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        (new SessionService())->unblock(TenantScope::requireId($user), (int) (Request::json()['id'] ?? 0));
        Response::ok([], 'Unblocked');
        return true;
    }

    private static function sessionBlocked(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        Response::ok(['blocked' => (new SessionService())->blocked(TenantScope::requireId($user))]);
        return true;
    }

    private static function sessionAdjustments(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        Response::ok(['adjustments' => (new SessionService())->adjustments(TenantScope::requireId($user))]);
        return true;
    }

    private static function orders(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        $status = Request::input('status');
        Response::ok(['orders' => (new PaymentService())->listOrders(TenantScope::requireId($user), $status ? (string) $status : null)]);
        return true;
    }

    private static function ordersManage(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'manager', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        $data = Request::json();
        $op = (string) ($data['op'] ?? '');
        if ($op === 'confirm' && $user['role'] === 'manager' && empty($data['force'])) {
            // managers can confirm; sellers cannot (not in roles here)
        }
        $res = (new PaymentService())->manageOrder(TenantScope::requireId($user), (int) ($data['id'] ?? 0), $op, $data);
        Response::ok(['data' => $res], 'Updated');
        return true;
    }

    private static function gatewaysSave(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        $items = Request::json()['gateways'] ?? Request::json();
        if (!is_array($items)) {
            Response::error('gateways array required', 422);
        }
        (new PaymentService())->updateGateways(TenantScope::requireId($user), $items);
        Response::ok([], 'Gateways updated');
        return true;
    }

    private static function voucherBatches(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        Response::ok(['batches' => (new VoucherService())->batches(TenantScope::requireId($user))]);
        return true;
    }

    private static function voucherPrint(AuthService $auth): bool
    {
        $batch = (string) (Request::input('batch') ?? '');
        $tenantId = (int) (Request::input('tenant_id') ?? 0);
        $user = $auth->currentUser();
        if ($user) {
            $tenantId = TenantScope::requireId($user);
        }
        if ($batch === '' || !$tenantId) {
            Response::error('batch and tenant required', 422);
        }
        Response::ok(['data' => (new VoucherService())->printPayload($tenantId, $batch)]);
        return true;
    }

    private static function voucherStatus(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        $data = Request::json();
        (new VoucherService())->setStatus(TenantScope::requireId($user), (int) ($data['id'] ?? 0), (string) ($data['to'] ?? ''));
        Response::ok([], 'Status updated');
        return true;
    }

    private static function sellers(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if ($user['role'] === 'reseller') {
            Response::ok(['me' => (new CommissionService())->sellerSummary((int) $user['id'])]);
            return true;
        }
        Response::ok(['sellers' => (new CommissionService())->listSellers(TenantScope::requireId($user))]);
        return true;
    }

    private static function sellersLink(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'superadmin', 'manager'], true)) {
            Response::error('Forbidden', 403);
        }
        $data = Request::json();
        $sellerId = (int) ($data['seller_id'] ?? 0);
        if (!$sellerId && !empty($data['phone'])) {
            $stmt = Database::pdo()->prepare('SELECT id FROM users WHERE phone = ? OR email = ? LIMIT 1');
            $phone = (string) $data['phone'];
            $stmt->execute([$phone, $phone]);
            $sellerId = (int) ($stmt->fetchColumn() ?: 0);
        }
        $summary = (new CommissionService())->linkSeller(
            TenantScope::requireId($user),
            $sellerId,
            (float) ($data['commission_percent'] ?? 10)
        );
        Response::ok(['data' => $summary], 'Seller linked');
        return true;
    }

    private static function sellersLock(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        $data = Request::json();
        (new CommissionService())->lockSeller((int) ($data['seller_id'] ?? 0), (string) ($data['reason'] ?? 'Unpaid commission'));
        Response::ok([], 'Seller locked');
        return true;
    }

    private static function sellersUnlock(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        (new CommissionService())->unlockSeller((int) (Request::json()['seller_id'] ?? 0));
        Response::ok([], 'Seller unlocked');
        return true;
    }

    private static function commissionMe(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        Response::ok(['data' => (new CommissionService())->sellerSummary((int) $user['id'])]);
        return true;
    }

    private static function commissionPay(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        $data = Request::json();
        $id = (int) ($data['id'] ?? 0);
        // Mark paid after manual / USSD confirmation (Snippe charge can be added later)
        $inv = (new CommissionService())->markInvoicePaid($id);
        Response::ok(['invoice' => $inv], 'Commission marked paid');
        return true;
    }

    private static function routerHealth(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        $id = (int) (Request::input('id') ?? 0);
        $svc = new RouterService();
        $router = $svc->get($id);
        if (!$router) {
            Response::error('Not found', 404);
        }
        if ($user['role'] !== 'superadmin') {
            TenantScope::assertOwns($user, (int) $router['tenant_id']);
        }
        $omada = new OmadaRadiusService();
        $poll = null;
        if (trim((string) ($router['host'] ?? '')) !== '' && ($router['vendor'] ?? '') === 'mikrotik') {
            $poll = $svc->pollOne($router);
        }
        Response::ok([
            'router_id' => $id,
            'poll' => $poll,
            'chain' => $omada->healthHints($router),
            'setup' => $omada->setupSheet($router),
        ]);
        return true;
    }

    private static function routerSetup(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        $id = (int) (Request::input('id') ?? 0);
        $router = (new RouterService())->get($id);
        if (!$router) {
            Response::error('Not found', 404);
        }
        if ($user['role'] !== 'superadmin') {
            TenantScope::assertOwns($user, (int) $router['tenant_id']);
        }
        $omada = new OmadaRadiusService();
        $omada->ensureRadiusSecret($id);
        $router = (new RouterService())->get($id);
        Response::ok(['setup' => $omada->setupSheet($router ?: [])]);
        return true;
    }

    private static function mobile(string $path, string $method, AuthService $auth): void
    {
        $route = substr($path, 3) ?: '/';
        $tokens = new ApiTokenService();

        if ($route === '/info' && $method === 'GET') {
            Response::ok([
                'name' => 'INVITEES NETWORK',
                'currency' => 'TZS',
                'portal_url' => rtrim((string) env('APP_URL', ''), '/') . '/pages/portal.html',
                'registration_open' => true,
                'features' => ['vouchers', 'snippe', 'mikrotik', 'omada_radius', 'commission'],
            ]);
            return;
        }

        if ($route === '/auth/login' && $method === 'POST') {
            $data = Request::json();
            $user = $auth->login(
                (string) ($data['username'] ?? $data['identifier'] ?? ''),
                (string) ($data['password'] ?? ''),
                null,
                null
            );
            // login establishes session; also issue token
            $full = Database::pdo()->prepare('SELECT * FROM users WHERE id = ?');
            $full->execute([(int) $user['id']]);
            $row = $full->fetch();
            if ($row && !empty($row['is_locked'])) {
                Response::error('Account locked', 423, ['home' => 'commission']);
            }
            $tok = $tokens->issue((int) $user['id'], (string) ($data['device_name'] ?? ''), (string) ($data['platform'] ?? ''));
            Response::ok(['token' => $tok['token'], 'expires_at' => $tok['expires_at'], 'user' => $user]);
            return;
        }

        if ($route === '/auth/register' && $method === 'POST') {
            $data = Request::json();
            $result = $auth->register([
                'role' => 'reseller',
                'full_name' => $data['full_name'] ?? '',
                'username' => $data['username'] ?? '',
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? '',
                'password' => $data['password'] ?? '',
            ]);
            Response::ok(['data' => $result], 'Registered');
            return;
        }

        $user = null;
        try {
            $user = $tokens->userFromRequest();
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'account_locked') {
                Response::error('Account locked', 423);
            }
            throw $e;
        }
        if (!$user) {
            Response::error('invalid_token', 401);
        }

        if ($route === '/me' && $method === 'GET') {
            Response::ok(['user' => $user, 'commission' => (new CommissionService())->sellerSummary((int) $user['id'])]);
            return;
        }
        if ($route === '/auth/logout' && $method === 'POST') {
            $tokens->revoke((int) $user['id']);
            Response::ok([], 'Logged out');
            return;
        }
        if ($route === '/dashboard' && $method === 'GET') {
            $tid = (int) ($user['tenant_id'] ?? 0);
            $stats = ['linked' => $tid > 0];
            if ($tid) {
                $pdo = Database::pdo();
                $q = $pdo->prepare("SELECT COUNT(*) FROM vouchers WHERE tenant_id = ? AND status = 'available'");
                $q->execute([$tid]);
                $stats['vouchers_available'] = (int) $q->fetchColumn();
                $stats['balance'] = (float) ($user['seller_balance'] ?? 0);
            }
            Response::ok(['stats' => $stats, 'user' => $user]);
            return;
        }
        if ($route === '/vouchers' && $method === 'GET') {
            $tid = (int) ($user['tenant_id'] ?? 0);
            if (!$tid) {
                Response::error('Seller not linked to a tenant', 422);
            }
            Response::ok(['vouchers' => (new VoucherService())->list($tid, 100, Request::input('status') ? (string) Request::input('status') : null)]);
            return;
        }
        if ($route === '/vouchers/generate' && $method === 'POST') {
            $tid = (int) ($user['tenant_id'] ?? 0);
            if (!$tid) {
                Response::error('Seller not linked to a tenant', 422);
            }
            $data = Request::json();
            $gen = (new VoucherService())->generate($tid, (int) ($data['package_id'] ?? 0), (int) ($data['quantity'] ?? $data['qty'] ?? 1), (int) $user['id']);
            Response::ok(['data' => $gen], 'Generated');
            return;
        }
        if ($route === '/packages' && $method === 'GET') {
            $tid = (int) ($user['tenant_id'] ?? 0);
            Response::ok(['packages' => $tid ? (new PackageService())->list($tid) : []]);
            return;
        }
        if ($route === '/routers' && $method === 'GET') {
            $tid = (int) ($user['tenant_id'] ?? 0);
            Response::ok(['routers' => $tid ? (new RouterService())->listForTenant($tid) : []]);
            return;
        }

        Response::error('Not found: /m' . $route, 404);
    }
}
