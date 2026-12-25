<?php

declare(strict_types=1);

namespace CampusCart\Controllers;

use CampusCart\Core\Request;
use CampusCart\Core\Response;
use CampusCart\Core\Session;
use CampusCart\Core\Validator;
use CampusCart\Middleware\AuthMiddleware;
use CampusCart\Services\WalletService;
use PDO;

final class WalletController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly WalletService $walletService
    ) {
    }

    public function show(Request $request): void
    {
        $user = AuthMiddleware::requireCustomer($this->pdo);
        Session::close();

        Response::success($this->walletService->getWallet($user['id']));
    }

    public function transactions(Request $request): void
    {
        $user = AuthMiddleware::requireCustomer($this->pdo);
        Session::close();

        $pg = Validator::pagination($request, 20, 100);
        Response::success($this->walletService->getTransactions($user['id'], $pg['page'], $pg['limit']));
    }

    public function topUp(Request $request): void
    {
        AuthMiddleware::requireCsrf($request);
        $user = AuthMiddleware::requireCustomer($this->pdo);
        Session::close();

        $amountKobo = Validator::requirePositiveInt($request->body, 'amount_kobo', 500000000);
        $data = $this->walletService->topUp($user['id'], $amountKobo, $request->ip);

        Response::success($data, 201);
    }
}
