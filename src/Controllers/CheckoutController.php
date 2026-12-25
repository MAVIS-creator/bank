<?php

declare(strict_types=1);

namespace CampusCart\Controllers;

use CampusCart\Core\Request;
use CampusCart\Core\Response;
use CampusCart\Core\Session;
use CampusCart\Core\Validator;
use CampusCart\Middleware\AuthMiddleware;
use CampusCart\Services\CheckoutService;
use PDO;

final class CheckoutController
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly CheckoutService $checkoutService,
        private readonly array $config
    ) {
    }

    public function checkout(Request $request): void
    {
        AuthMiddleware::requireCsrf($request);
        $user = AuthMiddleware::requireCustomer($this->pdo);
        Validator::forbidClientPricingFields($request->body);

        $idempotencyKey = (string) ($request->header('idempotency-key') ?? '');
        $expectedRevision = null;
        if (array_key_exists('cart_revision', $request->body) && $request->body['cart_revision'] !== null) {
            $expectedRevision = Validator::requirePositiveInt($request->body, 'cart_revision');
        }

        $pin = isset($request->body['pin']) && is_scalar($request->body['pin'])
            ? (string) $request->body['pin']
            : null;

        // Snapshot session cart and release PHP session lock before database transaction
        $sessionCart = Session::getCart();
        $actualRevision = Session::cartRevision();
        Session::close();

        $result = $this->checkoutService->process(
            $user['id'],
            $idempotencyKey,
            $expectedRevision,
            $sessionCart,
            $actualRevision,
            $request->ip,
            $pin
        );

        // Clear the purchased cart only if cart_revision was not modified while checkout ran
        if ($result['clear_cart']) {
            Session::start((string) ($this->config['security']['session_name'] ?? 'CAMPUSCART_SID'));
            if (Session::cartRevision() === $actualRevision) {
                Session::setCart([]);
            }
            Session::close();
        }

        Response::rawJson($result['http_status'], $result['raw_json']);
    }
}
