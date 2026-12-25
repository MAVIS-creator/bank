<?php

declare(strict_types=1);

namespace CampusCart\Controllers;

use CampusCart\Core\Request;
use CampusCart\Core\Response;
use CampusCart\Core\Session;
use CampusCart\Core\Validator;
use CampusCart\Middleware\AuthMiddleware;
use CampusCart\Services\OrderService;
use PDO;

final class OrderController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly OrderService $orderService
    ) {
    }

    public function index(Request $request): void
    {
        $user = AuthMiddleware::requireCustomer($this->pdo);
        Session::close();

        $pg = Validator::pagination($request, 20, 100);
        Response::success($this->orderService->listForCustomer($user['id'], $pg['page'], $pg['limit']));
    }

    /**
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): void
    {
        $user = AuthMiddleware::requireCustomer($this->pdo);
        Session::close();

        $orderId = Validator::positiveIdParam($params, 'id');
        Response::success($this->orderService->getForCustomer($user['id'], $orderId));
    }
}
