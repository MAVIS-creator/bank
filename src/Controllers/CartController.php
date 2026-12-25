<?php

declare(strict_types=1);

namespace CampusCart\Controllers;

use CampusCart\Core\Request;
use CampusCart\Core\Response;
use CampusCart\Core\Session;
use CampusCart\Core\Validator;
use CampusCart\Middleware\AuthMiddleware;
use CampusCart\Services\CartService;

final class CartController
{
    public function __construct(private readonly CartService $cartService)
    {
    }

    public function index(Request $request): void
    {
        $snapshot = $this->cartService->getSnapshot();
        Session::close();
        Response::success($snapshot);
    }

    public function addItem(Request $request): void
    {
        AuthMiddleware::requireCsrf($request);
        Validator::forbidClientPricingFields($request->body);

        $productId = Validator::requirePositiveInt($request->body, 'product_id');
        $quantity = Validator::requirePositiveInt($request->body, 'quantity', 999);

        $snapshot = $this->cartService->addItem($productId, $quantity);
        Session::close();
        Response::success($snapshot);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateItem(Request $request, array $params): void
    {
        AuthMiddleware::requireCsrf($request);
        Validator::forbidClientPricingFields($request->body);

        $productId = Validator::positiveIdParam($params, 'id');
        $quantity = Validator::requirePositiveInt($request->body, 'quantity', 999);

        $snapshot = $this->cartService->updateItemQuantity($productId, $quantity);
        Session::close();
        Response::success($snapshot);
    }

    /**
     * @param array<string, string> $params
     */
    public function removeItem(Request $request, array $params): void
    {
        AuthMiddleware::requireCsrf($request);
        $productId = Validator::positiveIdParam($params, 'id');

        $snapshot = $this->cartService->removeItem($productId);
        Session::close();
        Response::success($snapshot);
    }

    public function clear(Request $request): void
    {
        AuthMiddleware::requireCsrf($request);
        $snapshot = $this->cartService->clear();
        Session::close();
        Response::success($snapshot);
    }
}
