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
use DiMaria\Services\PlatformFees;
use DiMaria\Services\PortalPromoService;
use DiMaria\Services\PortalSettingsService;
use DiMaria\Services\RouterService;
use DiMaria\Services\SchemaMigrator;
use DiMaria\Services\SessionService;
use DiMaria\Services\TenantScope;
use DiMaria\Services\VoucherService;
use DiMaria\Services\WireGuardService;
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
                $path === '/portal/platform-defaults' && $method === 'GET' => self::portalPlatformGet($auth),
                $path === '/portal/platform-defaults' && $method === 'POST' => self::portalPlatformSave($auth),
                $path === '/portal/promos' && $method === 'GET' => self::portalPromosList($auth),
                $path === '/portal/promos' && $method === 'POST' => self::portalPromosSave($auth),
                $path === '/portal/promos/pause' && $method === 'POST' => self::portalPromosPause($auth),
                $path === '/portal/promo-suggestions' && $method === 'GET' => self::portalPromoSuggestions($auth),
                $path === '/portal/promo-events' && $method === 'POST' => self::portalPromoEvents($auth),
                $path === '/portal/promo-stats' && $method === 'GET' => self::portalPromoStats($auth),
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
                $path === '/commission/withdraw' && $method === 'POST' => self::commissionWithdraw($auth),
                $path === '/routers/health' && $method === 'GET' => self::routerHealth($auth),
                $path === '/routers/setup' && $method === 'GET' => self::routerSetup($auth),
                $path === '/routers/update' && $method === 'POST' => self::routerUpdate($auth),
                preg_match('#^/routers/(\d+)/wg/enroll$#', $path) === 1 && $method === 'POST' => self::wgEnroll($auth, $path),
                preg_match('#^/routers/(\d+)/wg/config$#', $path) === 1 && $method === 'GET' => self::wgConfig($auth, $path),
                preg_match('#^/routers/(\d+)/wg/routeros$#', $path) === 1 && $method === 'GET' => self::wgRouteros($auth, $path),
                preg_match('#^/routers/(\d+)/wg/status$#', $path) === 1 && $method === 'GET' => self::wgStatus($auth, $path),
                preg_match('#^/routers/(\d+)/wg$#', $path) === 1 && $method === 'DELETE' => self::wgRevoke($auth, $path),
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
        $siteId = (int) (Request::input('site_id') ?? 0) ?: null;
        $user = $auth->currentUser();
        if (!$tenantId && $user) {
            $tenantId = (int) (TenantScope::id($user) ?: 0);
        }
        if (!$tenantId) {
            Response::error('tenant_id required', 422);
        }
        $settings = (new PortalSettingsService())->get($tenantId);
        $promoSvc = new PortalPromoService();
        $active = $promoSvc->ensureAutoDaily($tenantId, $siteId);
        $allowPromoEdit = (new PlatformFees())->tenantPromoEditAllowed();
        Response::ok([
            'settings' => $settings,
            'active_promo' => $active,
            'copy' => $settings['copy'] ?? PortalSettingsService::defaultCopy(),
            'tenant_promo_edit' => $allowPromoEdit,
        ]);
        return true;
    }

    private static function portalSave(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'manager', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        $data = Request::json();
        $tid = self::resolvePortalTenantId($user, $data);
        if (($user['role'] ?? '') !== 'superadmin' && array_key_exists('promo_mode', $data)) {
            self::assertTenantPromoEditAllowed($user);
        }
        $row = (new PortalSettingsService())->save($tid, $data);
        Response::ok([
            'settings' => $row,
            'copy' => $row['copy'] ?? [],
            'tenant_promo_edit' => (new PlatformFees())->tenantPromoEditAllowed(),
        ], 'Saved');
        return true;
    }

    private static function portalPlatformGet(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (($user['role'] ?? '') !== 'superadmin') {
            Response::error('Forbidden', 403);
        }
        Response::ok(['defaults' => (new PortalSettingsService())->getPlatformDefaults()]);
        return true;
    }

    private static function portalPlatformSave(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (($user['role'] ?? '') !== 'superadmin') {
            Response::error('Forbidden', 403);
        }
        $row = (new PortalSettingsService())->savePlatformDefaults(Request::json());
        Response::ok(['defaults' => $row], 'Saved');
        return true;
    }

    private static function portalPromosList(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'manager', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        $tid = self::resolvePortalTenantId($user, ['tenant_id' => Request::input('tenant_id')]);
        $siteId = (int) (Request::input('site_id') ?? 0) ?: null;
        Response::ok(['promos' => (new PortalPromoService())->list($tid, $siteId)]);
        return true;
    }

    private static function portalPromosSave(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'manager', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        self::assertTenantPromoEditAllowed($user);
        $data = Request::json();
        $tid = self::resolvePortalTenantId($user, $data);
        $promo = (new PortalPromoService())->save($tid, $data, (int) ($user['id'] ?? 0));
        Response::ok(['promo' => $promo], 'Promo saved');
        return true;
    }

    private static function portalPromosPause(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'manager', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        self::assertTenantPromoEditAllowed($user);
        $data = Request::json();
        $tid = self::resolvePortalTenantId($user, $data);
        $status = (string) ($data['status'] ?? 'paused');
        $promo = (new PortalPromoService())->setStatus($tid, (int) ($data['id'] ?? 0), $status);
        Response::ok(['promo' => $promo], 'Updated');
        return true;
    }

    private static function portalPromoSuggestions(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'manager', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        $tid = self::resolvePortalTenantId($user, ['tenant_id' => Request::input('tenant_id')]);
        $siteId = (int) (Request::input('site_id') ?? 0) ?: null;
        Response::ok(['suggestions' => (new PortalPromoService())->suggestions($tid, $siteId)]);
        return true;
    }

    private static function portalPromoEvents(AuthService $auth): bool
    {
        $data = Request::json();
        $tenantId = (int) ($data['tenant_id'] ?? Request::input('tenant_id') ?? 0);
        if (!$tenantId) {
            Response::error('tenant_id required', 422);
        }
        $promoId = (int) ($data['promo_id'] ?? 0);
        $event = (string) ($data['event'] ?? '');
        $siteId = isset($data['site_id']) ? (int) $data['site_id'] : null;
        $sessionKey = isset($data['session_key']) ? (string) $data['session_key'] : null;
        (new PortalPromoService())->trackEvent($tenantId, $promoId, $event, $siteId ?: null, $sessionKey);
        Response::ok(['tracked' => true]);
        return true;
    }

    private static function portalPromoStats(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'manager', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        $tid = self::resolvePortalTenantId($user, ['tenant_id' => Request::input('tenant_id')]);
        $from = Request::input('from');
        $to = Request::input('to');
        Response::ok([
            'stats' => (new PortalPromoService())->stats(
                $tid,
                $from ? (string) $from : null,
                $to ? (string) $to : null
            ),
        ]);
        return true;
    }

    /** @param array<string, mixed> $user */
    private static function resolvePortalTenantId(array $user, ?array $data = null): int
    {
        if (($user['role'] ?? '') === 'superadmin') {
            $tid = (int) (($data['tenant_id'] ?? Request::input('tenant_id') ?? 0) ?: 0);
            if ($tid > 0) {
                return $tid;
            }
            $own = TenantScope::id($user);
            if ($own) {
                return $own;
            }
            Response::error('tenant_id required for superadmin', 422);
        }
        return TenantScope::requireId($user);
    }

    /** @param array<string, mixed> $user */
    private static function assertTenantPromoEditAllowed(array $user): void
    {
        if (($user['role'] ?? '') === 'superadmin') {
            return;
        }
        if (!(new PlatformFees())->tenantPromoEditAllowed()) {
            Response::error('Promo editing is disabled by Super Admin', 403);
        }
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
        if ($op === 'confirm') {
            $data['_confirm_note'] = (string) ($data['note'] ?? '');
            $user['_confirm_note'] = (string) ($data['note'] ?? '');
        }
        $tid = $user['role'] === 'superadmin' && !empty($data['tenant_id'])
            ? (int) $data['tenant_id']
            : TenantScope::requireId($user);
        $res = (new PaymentService())->manageOrder($tid, (int) ($data['id'] ?? 0), $op, $data, $user);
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
        if (!in_array($user['role'], ['superadmin', 'bizowner'], true)) {
            Response::error('Only Super Admin or business owner can mark commission invoices paid.', 403);
        }
        $data = Request::json();
        $id = (int) ($data['id'] ?? 0);
        $inv = (new CommissionService())->markInvoicePaid($id, (int) $user['id'], (string) $user['role']);
        if ($user['role'] === 'bizowner') {
            TenantScope::assertOwns($user, (int) ($inv['tenant_id'] ?? 0));
        }
        Response::ok(['invoice' => $inv], 'Commission marked paid');
        return true;
    }

    private static function commissionWithdraw(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['reseller', 'installer', 'superadmin'], true)) {
            Response::error('Forbidden', 403);
        }
        $data = Request::json();
        $sellerId = (int) ($data['seller_id'] ?? $user['id']);
        if ($user['role'] !== 'superadmin' && $sellerId !== (int) $user['id']) {
            Response::error('Forbidden', 403);
        }
        $phone = (string) ($data['phone'] ?? $user['phone'] ?? '');
        $amount = (float) ($data['amount'] ?? 0);
        try {
            $res = (new CommissionService())->withdrawSeller($sellerId, $amount, $phone, (int) $user['id']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 422);
        }
        Response::ok(['data' => $res], $res['message'] ?? 'Seller payout submitted');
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

    private static function routerUpdate(AuthService $auth): bool
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'superadmin', 'manager', 'installer'], true)) {
            Response::error('Forbidden', 403);
        }
        $data = Request::json();
        $id = (int) ($data['router_id'] ?? $data['id'] ?? 0);
        $svc = new RouterService();
        $router = $svc->get($id);
        if (!$router) {
            Response::error('Router not found', 404);
        }
        if ($user['role'] !== 'superadmin') {
            TenantScope::assertOwns($user, (int) $router['tenant_id']);
        }
        $updated = $svc->updateCredentials($id, $data);
        if ($updated) {
            unset($updated['api_pass_enc']);
        }
        Response::ok(['router' => $updated], 'Router updated');
        return true;
    }

    private static function wgRouterId(string $path): int
    {
        if (preg_match('#^/routers/(\d+)/wg#', $path, $m)) {
            return (int) $m[1];
        }
        return 0;
    }

    private static function wgLoadRouter(AuthService $auth, string $path): array
    {
        $user = $auth->requireLogin();
        if (!in_array($user['role'], ['bizowner', 'superadmin', 'manager', 'installer'], true)) {
            Response::error('Forbidden', 403);
        }
        $id = self::wgRouterId($path);
        $router = (new RouterService())->get($id);
        if (!$router) {
            Response::error('Router not found', 404);
        }
        if ($user['role'] !== 'superadmin') {
            TenantScope::assertOwns($user, (int) $router['tenant_id']);
        }
        return $router;
    }

    private static function wgEnroll(AuthService $auth, string $path): bool
    {
        $router = self::wgLoadRouter($auth, $path);
        SchemaMigrator::run();
        $res = (new WireGuardService())->enroll($router);
        Response::ok($res, $res['message'] ?? 'OK');
        return true;
    }

    private static function wgConfig(AuthService $auth, string $path): bool
    {
        $router = self::wgLoadRouter($auth, $path);
        $wg = new WireGuardService();
        $peer = $wg->peerForRouter((int) $router['id']);
        if (!$peer) {
            Response::error('Not enrolled', 404);
        }
        $conf = $wg->buildConf($peer);
        if ((string) (Request::input('download') ?? '') === '1') {
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: attachment; filename="invitees-router-' . (int) $router['id'] . '.conf"');
            echo $conf;
            exit;
        }
        Response::ok(['conf' => $conf, 'peer' => ['id' => (int) $peer['id'], 'address_cidr' => $peer['address_cidr']]]);
        return true;
    }

    private static function wgRouteros(AuthService $auth, string $path): bool
    {
        $router = self::wgLoadRouter($auth, $path);
        $wg = new WireGuardService();
        $peer = $wg->peerForRouter((int) $router['id']);
        if (!$peer) {
            Response::error('Not enrolled', 404);
        }
        $rsc = $wg->buildRosScript($peer, $router);
        if ((string) (Request::input('download') ?? '') === '1') {
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: attachment; filename="invitees-router-' . (int) $router['id'] . '.rsc"');
            echo $rsc;
            exit;
        }
        Response::ok(['rsc' => $rsc]);
        return true;
    }

    private static function wgStatus(AuthService $auth, string $path): bool
    {
        $router = self::wgLoadRouter($auth, $path);
        $res = (new WireGuardService())->status($router);
        Response::ok($res, $res['message'] ?? 'OK');
        return true;
    }

    private static function wgRevoke(AuthService $auth, string $path): bool
    {
        $router = self::wgLoadRouter($auth, $path);
        $res = (new WireGuardService())->revoke($router);
        Response::ok($res, $res['message'] ?? 'OK');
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
                'portal_url' => app_url('/pages/portal.html'),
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
