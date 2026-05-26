<?php
// ================================================================
// CREDPAL API — Front Controller
// Place this file at: C:\xampp\htdocs\credpal\index.php
// API Base URL:        http://localhost/credpal/
// ================================================================

declare(strict_types=1);

// ---- CORS (allow all origins for localhost dev) ----
header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ---- Autoload: require all core files ----
$root = __DIR__;

require $root . '/config/database.php';
require $root . '/config/app.php';

require $root . '/core/DB.php';
require $root . '/core/Response.php';
require $root . '/core/Request.php';
require $root . '/core/Router.php';

require $root . '/middleware/Auth.php';
require $root . '/helpers/Helper.php';

// ---- Controllers ----
require $root . '/modules/auth/AuthController.php';
require $root . '/modules/users/UsersController.php';
require $root . '/modules/users/GuarantorsController.php';
require $root . '/modules/products/ProductsController.php';
require $root . '/modules/orders/OrdersController.php';
require $root . '/modules/orders/CreditAccountsController.php';
require $root . '/modules/payments/PaymentsController.php';
require $root . '/modules/disputes/DisputesController.php';
require $root . '/modules/notifications/NotificationsController.php';
require $root . '/modules/analytics/AnalyticsController.php';

// ---- Uploads directory ----
if (!is_dir(UPLOAD_DIR)) {
    mkdir(UPLOAD_DIR, 0755, true);
}

// ================================================================
// ROUTES
// ================================================================

// ---- Health check ----
Router::get('/health', function (array $p): void {
    Response::success([
        'app'     => APP_NAME,
        'version' => APP_VERSION,
        'env'     => APP_ENV,
        'time'    => date('Y-m-d H:i:s'),
    ], 'CredPal API is running');
});

// ---- AUTH ----
Router::post('/auth/register',        [AuthController::class, 'register']);
Router::post('/auth/login',           [AuthController::class, 'login']);
Router::post('/auth/logout',          [AuthController::class, 'logout']);
Router::get ('/auth/me',              [AuthController::class, 'me']);
Router::put ('/auth/me',              [AuthController::class, 'updateProfile']);
Router::post('/auth/change-password', [AuthController::class, 'changePassword']);
Router::post('/auth/set-pin',         [AuthController::class, 'setPin']);

// ---- RELATIONSHIPS (Supplier ↔ Retailer) ----
Router::post  ('/relationships',                       [UsersController::class, 'linkRequest']);
Router::get   ('/relationships',                       [UsersController::class, 'myRelationships']);
Router::patch ('/relationships/{id}/respond',          [UsersController::class, 'respondToLink']);
Router::patch ('/relationships/{id}/credit-limit',     [UsersController::class, 'updateCreditLimit']);

// ---- ADMIN: USER MANAGEMENT ----
Router::get   ('/admin/users',             [UsersController::class, 'adminListUsers']);
Router::get   ('/admin/users/{id}',        [UsersController::class, 'adminShowUser']);
Router::patch ('/admin/users/{id}/kyc',    [UsersController::class, 'adminUpdateKyc']);
Router::patch ('/admin/users/{id}/status', [UsersController::class, 'adminUpdateStatus']);

// ---- PRODUCTS ----
Router::get   ('/products',            [ProductsController::class, 'index']);
Router::post  ('/products',            [ProductsController::class, 'create']);
Router::get   ('/products/{id}',       [ProductsController::class, 'show']);
Router::put   ('/products/{id}',       [ProductsController::class, 'update']);
Router::patch ('/products/{id}/status',[ProductsController::class, 'updateStatus']);
Router::delete('/products/{id}',       [ProductsController::class, 'delete']);

// ---- ORDERS ----
Router::get   ('/orders',                     [OrdersController::class, 'index']);
Router::post  ('/orders',                     [OrdersController::class, 'create']);
Router::get   ('/orders/{id}',                [OrdersController::class, 'show']);
Router::patch ('/orders/{id}/confirm',        [OrdersController::class, 'confirm']);
Router::patch ('/orders/{id}/dispatch',       [OrdersController::class, 'dispatch']);
Router::patch ('/orders/{id}/deliver',        [OrdersController::class, 'confirmDelivery']);
Router::patch ('/orders/{id}/cancel',         [OrdersController::class, 'cancel']);

// ---- CREDIT ACCOUNTS ----
Router::get   ('/credit-accounts',                              [CreditAccountsController::class, 'index']);
Router::get   ('/credit-accounts/with/{partner_id}',            [CreditAccountsController::class, 'withPartner']);
Router::get   ('/credit-accounts/{id}',                         [CreditAccountsController::class, 'show']);
Router::get   ('/credit-accounts/{id}/transactions',            [CreditAccountsController::class, 'transactions']);
Router::patch ('/credit-accounts/{id}/freeze',                  [CreditAccountsController::class, 'freeze']);
Router::patch ('/credit-accounts/{id}/unfreeze',                [CreditAccountsController::class, 'unfreeze']);
Router::post  ('/credit-accounts/{id}/manual-adjustment',       [CreditAccountsController::class, 'manualAdjustment']);

// ---- PAYMENTS ----
Router::get   ('/payments',          [PaymentsController::class, 'index']);
Router::post  ('/payments',          [PaymentsController::class, 'create']);
Router::get   ('/payments/{id}',     [PaymentsController::class, 'show']);
Router::patch ('/payments/{id}/confirm', [PaymentsController::class, 'confirm']);
Router::patch ('/payments/{id}/reject',  [PaymentsController::class, 'reject']);

// ---- DISPUTES ----
Router::get   ('/disputes',               [DisputesController::class, 'index']);
Router::post  ('/disputes',               [DisputesController::class, 'create']);
Router::get   ('/disputes/{id}',          [DisputesController::class, 'show']);
Router::post  ('/disputes/{id}/respond',  [DisputesController::class, 'respond']);
Router::patch ('/disputes/{id}/resolve',  [DisputesController::class, 'resolve']);

// ---- NOTIFICATIONS ----
Router::get   ('/notifications',          [NotificationsController::class, 'index']);
Router::patch ('/notifications/{id}/read',[NotificationsController::class, 'markRead']);
Router::post  ('/notifications/read-all', [NotificationsController::class, 'markAllRead']);
Router::delete('/notifications/{id}',     [NotificationsController::class, 'delete']);

// ---- ANALYTICS ----
Router::get('/analytics/dashboard',   [AnalyticsController::class, 'dashboard']);
Router::get('/analytics/credit-book', [AnalyticsController::class, 'creditBook']);
Router::get('/analytics/overdue',     [AnalyticsController::class, 'overdueReport']);

// ---- GUARANTORS ----
Router::get   ('/guarantors',      [GuarantorsController::class, 'index']);
Router::post  ('/guarantors',      [GuarantorsController::class, 'create']);
Router::delete('/guarantors/{id}', [GuarantorsController::class, 'delete']);

// ================================================================
// DISPATCH
// ================================================================

// Get URI relative to this file's directory in XAMPP
// e.g. /credpal/auth/login → /auth/login
$scriptDir  = dirname($_SERVER['SCRIPT_NAME']);  // e.g. /credpal
$requestUri = $_SERVER['REQUEST_URI'];
$path       = substr($requestUri, strlen($scriptDir)) ?: '/';

// Strip query string
$path = strtok($path, '?') ?: '/';

Router::dispatch(Request::method(), $path);
