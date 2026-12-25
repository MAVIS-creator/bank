<?php

declare(strict_types=1);

namespace CampusCart\Controllers;

use CampusCart\Core\ApiException;
use CampusCart\Core\Request;
use CampusCart\Core\Response;
use CampusCart\Core\Session;
use CampusCart\Core\Validator;
use CampusCart\Middleware\AuthMiddleware;
use CampusCart\Services\AdminService;
use CampusCart\Services\OrderService;
use CampusCart\Services\ProductService;
use CampusCart\Services\WalletService;
use PDO;

final class AdminController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AdminService $adminService,
        private readonly ProductService $productService,
        private readonly OrderService $orderService,
        private readonly WalletService $walletService
    ) {
    }

    public function dashboard(Request $request): void
    {
        AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        Response::success($this->adminService->dashboard());
    }

    public function products(Request $request): void
    {
        AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $q = $request->queryString('q');
        $category = $request->queryString('category');
        $status = $request->queryString('status', 'all');
        $pg = Validator::pagination($request, 20, 100);

        Response::success($this->productService->listAdmin($q, $category, $status, $pg['page'], $pg['limit']));
    }

    public function createProduct(Request $request): void
    {
        AuthMiddleware::requireCsrf($request);
        $admin = AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $name = Validator::requireString($request->body, 'name', 2, 120);
        $description = Validator::requireString($request->body, 'description', 2, 2000);
        $category = Validator::requireString($request->body, 'category', 2, 60);
        $priceKobo = Validator::requirePositiveInt($request->body, 'price_kobo', 1000000000);
        $stock = Validator::requireNonNegativeInt($request->body, 'stock', 1000000);
        $icon = isset($request->body['icon']) && is_scalar($request->body['icon']) && trim((string) $request->body['icon']) !== ''
            ? mb_substr(trim((string) $request->body['icon']), 0, 8, 'UTF-8')
            : '📦';

        $created = $this->productService->create($name, $description, $category, $priceKobo, $stock, $icon, $admin['id'], $request->ip);
        Response::success($created, 201);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateProduct(Request $request, array $params): void
    {
        AuthMiddleware::requireCsrf($request);
        $admin = AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $id = Validator::positiveIdParam($params, 'id');
        $fields = [];

        if (array_key_exists('name', $request->body)) {
            $fields['name'] = Validator::requireString($request->body, 'name', 2, 120);
        }
        if (array_key_exists('description', $request->body)) {
            $fields['description'] = Validator::requireString($request->body, 'description', 2, 2000);
        }
        if (array_key_exists('category', $request->body)) {
            $fields['category'] = Validator::requireString($request->body, 'category', 2, 60);
        }
        if (array_key_exists('price_kobo', $request->body)) {
            $fields['price_kobo'] = Validator::requirePositiveInt($request->body, 'price_kobo', 1000000000);
        }
        if (array_key_exists('icon', $request->body) && is_scalar($request->body['icon'])) {
            $fields['icon'] = mb_substr(trim((string) $request->body['icon']), 0, 8, 'UTF-8') ?: '📦';
        }
        if (array_key_exists('is_active', $request->body)) {
            $fields['is_active'] = filter_var($request->body['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($fields['is_active'] === null) {
                throw new ApiException(422, 'VALIDATION_ERROR', "Field 'is_active' must be a boolean.");
            }
        }
        if (array_key_exists('active', $request->body) && !array_key_exists('is_active', $request->body)) {
            $fields['is_active'] = filter_var($request->body['active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($fields['is_active'] === null) {
                throw new ApiException(422, 'VALIDATION_ERROR', "Field 'active' must be a boolean.");
            }
        }

        if ($fields === []) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Provide at least one field to update.');
        }

        $updated = $this->productService->update($id, $fields, $admin['id'], $request->ip);
        Response::success($updated);
    }

    /**
     * @param array<string, string> $params
     */
    public function adjustStock(Request $request, array $params): void
    {
        AuthMiddleware::requireCsrf($request);
        $admin = AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $id = Validator::positiveIdParam($params, 'id');
        $delta = Validator::requireSignedInt($request->body, 'delta', -100000, 100000);

        $updated = $this->productService->adjustStock($id, $delta, $admin['id'], $request->ip);
        Response::success($updated);
    }

    /**
     * @param array<string, string> $params
     */
    public function uploadProductImage(Request $request, array $params): void
    {
        AuthMiddleware::requireCsrf($request);
        $admin = AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $id = Validator::positiveIdParam($params, 'id');
        if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
            throw new ApiException(422, 'VALIDATION_ERROR', "Multipart file field 'image' is required.");
        }

        $updated = $this->productService->uploadImage($id, $_FILES['image'], $admin['id'], $request->ip);
        Response::success($updated);
    }

    /**
     * @param array<string, string> $params
     */
    public function deactivateProduct(Request $request, array $params): void
    {
        AuthMiddleware::requireCsrf($request);
        $admin = AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $id = Validator::positiveIdParam($params, 'id');
        $deactivated = $this->productService->deactivate($id, $admin['id'], $request->ip);
        Response::success($deactivated);
    }

    public function orders(Request $request): void
    {
        AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $pg = Validator::pagination($request, 20, 100);
        $q = $request->queryString('q');
        Response::success($this->orderService->listForAdmin($pg['page'], $pg['limit'], $q));
    }

    /**
     * @param array<string, string> $params
     */
    public function showOrder(Request $request, array $params): void
    {
        AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $orderId = Validator::positiveIdParam($params, 'id');
        Response::success($this->orderService->getForAdmin($orderId));
    }

    public function customers(Request $request): void
    {
        AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $pg = Validator::pagination($request, 20, 100);
        $q = $request->queryString('q');
        Response::success($this->adminService->listCustomers($pg['page'], $pg['limit'], $q));
    }

    /**
     * @param array<string, string> $params
     */
    public function creditCustomerWallet(Request $request, array $params): void
    {
        AuthMiddleware::requireCsrf($request);
        $admin = AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $customerId = Validator::positiveIdParam($params, 'id');
        $amountKobo = Validator::requirePositiveInt($request->body, 'amount_kobo', 500000000);
        $reason = isset($request->body['reason']) && is_scalar($request->body['reason'])
            ? mb_substr(trim((string) $request->body['reason']), 0, 180, 'UTF-8')
            : '';

        $data = $this->walletService->adminCredit($customerId, $amountKobo, $reason, $admin['id'], $request->ip);
        Response::success($data, 201);
    }

    public function transactions(Request $request): void
    {
        AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $pg = Validator::pagination($request, 20, 100);
        $type = $request->queryString('type');
        Response::success($this->adminService->listTransactions($pg['page'], $pg['limit'], $type));
    }

    public function auditLogs(Request $request): void
    {
        AuthMiddleware::requireAdmin($this->pdo);
        Session::close();

        $pg = Validator::pagination($request, 20, 100);
        $action = $request->queryString('action');
        Response::success($this->adminService->listAuditLogs($pg['page'], $pg['limit'], $action));
    }
}
