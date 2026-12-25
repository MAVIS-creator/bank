<?php

declare(strict_types=1);

/**
 * CampusCart REST API Front Controller (/api/v1/*)
 */

// Never leak PHP warnings/notices into JSON responses
ini_set('display_errors', '0');
error_reporting(E_ALL);

// Zero-dependency PSR-4 autoloader for CampusCart\*
spl_autoload_register(static function (string $class): void {
    $prefix = 'CampusCart\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = dirname(__DIR__, 2) . '/src/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use CampusCart\Controllers\AdminController;
use CampusCart\Controllers\AuthController;
use CampusCart\Controllers\CartController;
use CampusCart\Controllers\CheckoutController;
use CampusCart\Controllers\OrderController;
use CampusCart\Controllers\ProductController;
use CampusCart\Controllers\WalletController;
use CampusCart\Core\ApiException;
use CampusCart\Core\Database;
use CampusCart\Core\Request;
use CampusCart\Core\Response;
use CampusCart\Core\Router;
use CampusCart\Core\Session;
use CampusCart\Services\AdminService;
use CampusCart\Services\AuthService;
use CampusCart\Services\CartService;
use CampusCart\Services\CheckoutService;
use CampusCart\Services\OrderService;
use CampusCart\Services\ProductService;
use CampusCart\Services\WalletService;

$config = require dirname(__DIR__, 2) . '/config/config.php';
date_default_timezone_set((string) ($config['app']['timezone'] ?? 'UTC'));

try {
    Session::start((string) ($config['security']['session_name'] ?? 'CAMPUSCART_SID'));

    $pdo = Database::connect($config['db']);
    $request = Request::capture();

    // Instantiate services
    $authService = new AuthService($pdo, $config);
    $productService = new ProductService($pdo, $config);
    $cartService = new CartService($pdo);
    $walletService = new WalletService($pdo, $config);
    $checkoutService = new CheckoutService($pdo, $walletService);
    $orderService = new OrderService($pdo);
    $adminService = new AdminService($pdo, $config);

    // Instantiate controllers
    $auth = new AuthController($pdo, $authService);
    $products = new ProductController($productService);
    $cart = new CartController($cartService);
    $wallet = new WalletController($pdo, $walletService);
    $checkout = new CheckoutController($pdo, $checkoutService, $config);
    $orders = new OrderController($pdo, $orderService);
    $admin = new AdminController($pdo, $adminService, $productService, $orderService, $walletService);

    $router = new Router();

    // Authentication & session
    $router->get('/auth/session', [$auth, 'session']);
    $router->post('/auth/register', [$auth, 'register']);
    $router->post('/auth/login', [$auth, 'login']);
    $router->post('/auth/logout', [$auth, 'logout']);
    $router->get('/auth/me', [$auth, 'me']);
    $router->patch('/auth/me', [$auth, 'updateMe']);

    // Catalogue
    $router->get('/products', [$products, 'index']);
    $router->get('/products/{id}', [$products, 'show']);
    $router->get('/categories', [$products, 'categories']);

    // Session cart
    $router->get('/cart', [$cart, 'index']);
    $router->post('/cart/items', [$cart, 'addItem']);
    $router->patch('/cart/items/{id}', [$cart, 'updateItem']);
    $router->delete('/cart/items/{id}', [$cart, 'removeItem']);
    $router->delete('/cart', [$cart, 'clear']);

    // Customer wallet, P2P transfers, Transaction PIN, checkout & orders
    $router->get('/wallet', [$wallet, 'show']);
    $router->get('/wallet/transactions', [$wallet, 'transactions']);
    $router->post('/wallet/topup', [$wallet, 'topUp']);
    $router->post('/wallet/pin', [$wallet, 'setPin']);
    $router->get('/wallet/recipient', [$wallet, 'lookupRecipient']);
    $router->post('/wallet/transfer', [$wallet, 'transfer']);
    $router->get('/wallet/transfers', [$wallet, 'transfers']);
    $router->post('/checkout', [$checkout, 'checkout']);
    $router->get('/orders', [$orders, 'index']);
    $router->get('/orders/{id}', [$orders, 'show']);

    // Administrator
    $router->get('/admin/dashboard', [$admin, 'dashboard']);
    $router->get('/admin/products', [$admin, 'products']);
    $router->post('/admin/products', [$admin, 'createProduct']);
    $router->patch('/admin/products/{id}', [$admin, 'updateProduct']);
    $router->post('/admin/products/{id}/stock', [$admin, 'adjustStock']);
    $router->post('/admin/products/{id}/image', [$admin, 'uploadProductImage']);
    $router->delete('/admin/products/{id}', [$admin, 'deactivateProduct']);
    $router->get('/admin/orders', [$admin, 'orders']);
    $router->get('/admin/orders/{id}', [$admin, 'showOrder']);
    $router->get('/admin/customers', [$admin, 'customers']);
    $router->post('/admin/customers/{id}/wallet/credit', [$admin, 'creditCustomerWallet']);
    $router->get('/admin/transactions', [$admin, 'transactions']);
    $router->get('/admin/audit-logs', [$admin, 'auditLogs']);

    $router->dispatch($request);
} catch (ApiException $e) {
    Response::error($e->httpStatus, $e->errorCode, $e->getMessage(), $e->details);
} catch (PDOException $e) {
    error_log('[CampusCart DB Error] ' . $e->getMessage());
    $debug = (bool) ($config['app']['debug'] ?? false);
    Response::error(
        500,
        'DATABASE_ERROR',
        $debug ? $e->getMessage() : 'A database error occurred while processing your request.'
    );
} catch (Throwable $e) {
    error_log('[CampusCart Server Error] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    $debug = (bool) ($config['app']['debug'] ?? false);
    Response::error(
        500,
        'INTERNAL_SERVER_ERROR',
        $debug ? $e->getMessage() : 'An unexpected server error occurred.'
    );
}
