<?php
declare(strict_types=1);

/**
 * KB-obj API — single entry point / router.
 *
 * Run locally (index.php acts as the router script):
 *   php -S localhost:8000 -t public public/index.php
 */

// When running under the PHP built-in server, let real static files
// (app.html, etc.) be served as-is instead of routed through the API.
if (php_sapi_name() === 'cli-server') {
    $requested = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
    $file = __DIR__ . $requested;
    if ($requested !== '/' && $requested !== '/index.php' && is_file($file)) {
        return false;
    }
}

use KBObj\Response;
use KBObj\Controllers\AuthController;
use KBObj\Controllers\ProductController;
use KBObj\Controllers\SaleController;
use KBObj\Controllers\ReportController;
use KBObj\Controllers\AccountController;

// --- PSR-4-ish autoloader (no Composer required) --------------------------
spl_autoload_register(static function (string $class): void {
    $prefix = 'KBObj\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// --- CORS (allow a separate frontend to call the API) ---------------------
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// --- Fatal error safety net -----------------------------------------------
set_exception_handler(static function (Throwable $e): void {
    error_log((string) $e);
    Response::json(['error' => 'Internal server error'], 500);
});

// --- Resolve method + path ------------------------------------------------
$method = $_SERVER['REQUEST_METHOD'];
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/', '/');
if ($path === '') {
    $path = '/';
}

// --- Routes ---------------------------------------------------------------
$auth = new AuthController();
$products = new ProductController();
$sales = new SaleController();
$reports = new ReportController();
$account = new AccountController();

// Serve the web POS frontend at / and /app
if ($method === 'GET' && ($path === '/' || $path === '/app')) {
    $html = __DIR__ . '/app.html';
    if (is_file($html)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($html);
        exit;
    }
}

// Health check / API index
if ($path === '/api') {
    Response::json([
        'service' => 'KB-obj API',
        'status'  => 'ok',
        'endpoints' => [
            'POST /api/register',
            'POST /api/login',
            'GET  /api/me',
            'POST /api/logout',
            'GET|POST /api/products',
            'GET|PUT|DELETE /api/products/{id}',
            'GET|POST /api/sales',
            'GET /api/sales/{id}',
            'GET /api/reports/summary',
            'GET /api/reports/best-sellers',
            'GET /api/reports/low-stock',
            'GET /api/account',
            'POST /api/buy',
        ],
    ]);
}

// Static routes
$routes = [
    'POST /api/register' => fn() => $auth->register(),
    'POST /api/login'    => fn() => $auth->login(),
    'GET /api/me'        => fn() => $auth->me(),
    'POST /api/logout'   => fn() => $auth->logout(),
    'GET /api/products'  => fn() => $products->index(),
    'POST /api/products' => fn() => $products->store(),
    'GET /api/sales'     => fn() => $sales->index(),
    'POST /api/sales'    => fn() => $sales->store(),
    'GET /api/reports/summary'      => fn() => $reports->summary(),
    'GET /api/reports/best-sellers' => fn() => $reports->bestSellers(),
    'GET /api/reports/low-stock'    => fn() => $reports->lowStock(),
    'GET /api/account'  => fn() => $account->show(),
    'POST /api/buy'     => fn() => $account->buy(),
];

$key = "$method $path";
if (isset($routes[$key])) {
    $routes[$key]();
}

// Parameterised routes: /api/products/{id} and /api/sales/{id}
if (preg_match('#^/api/products/(\d+)$#', $path, $m)) {
    $id = (int) $m[1];
    match ($method) {
        'GET'    => $products->show($id),
        'PUT'    => $products->update($id),
        'DELETE' => $products->destroy($id),
        default  => Response::error('Method not allowed', 405),
    };
}
if (preg_match('#^/api/sales/(\d+)$#', $path, $m)) {
    match ($method) {
        'GET'   => $sales->show((int) $m[1]),
        default => Response::error('Method not allowed', 405),
    };
}

Response::json(['error' => 'Not found'], 404);
