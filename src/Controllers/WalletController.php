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

    public function setPin(Request $request): void
    {
        AuthMiddleware::requireCsrf($request);
        $user = AuthMiddleware::requireCustomer($this->pdo);
        Session::close();

        $newPin = Validator::requirePin($request->body, 'pin');
        $currentPin = isset($request->body['current_pin']) && is_scalar($request->body['current_pin'])
            ? trim((string) $request->body['current_pin'])
            : null;
        $password = isset($request->body['password']) && is_string($request->body['password'])
            ? $request->body['password']
            : null;

        $wallet = $this->walletService->setPin($user['id'], $newPin, $currentPin, $password, $request->ip);
        Response::success($wallet, 200);
    }

    public function lookupRecipient(Request $request): void
    {
        $user = AuthMiddleware::requireCustomer($this->pdo);
        Session::close();

        $q = $request->queryString('q');
        Response::success($this->walletService->lookupRecipient($user['id'], $q));
    }

    public function transfer(Request $request): void
    {
        AuthMiddleware::requireCsrf($request);
        $user = AuthMiddleware::requireCustomer($this->pdo);
        Session::close();

        $recipient = Validator::requireString($request->body, 'recipient', 3, 190);
        $amountKobo = Validator::requirePositiveInt($request->body, 'amount_kobo', 500000000);
        $pin = isset($request->body['pin']) && is_scalar($request->body['pin']) ? (string) $request->body['pin'] : null;
        $note = isset($request->body['note']) && is_scalar($request->body['note']) ? (string) $request->body['note'] : '';
        $idempotencyKey = (string) ($request->header('idempotency-key') ?? '');

        $result = $this->walletService->transfer(
            $user['id'],
            $recipient,
            $amountKobo,
            $pin,
            $note,
            $idempotencyKey,
            $request->ip
        );

        Response::rawJson($result['http_status'], $result['raw_json']);
    }

    public function transfers(Request $request): void
    {
        $user = AuthMiddleware::requireCustomer($this->pdo);
        Session::close();

        $pg = Validator::pagination($request, 20, 100);
        Response::success($this->walletService->getTransfers($user['id'], $pg['page'], $pg['limit']));
    }
}
