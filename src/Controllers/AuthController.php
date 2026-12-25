<?php

declare(strict_types=1);

namespace CampusCart\Controllers;

use CampusCart\Core\Request;
use CampusCart\Core\Response;
use CampusCart\Core\Session;
use CampusCart\Core\Validator;
use CampusCart\Middleware\AuthMiddleware;
use CampusCart\Services\AuthService;
use PDO;

final class AuthController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthService $authService
    ) {
    }

    public function session(Request $request): void
    {
        $user = AuthMiddleware::currentUser($this->pdo);
        $cart = Session::getCart();
        $cartCount = array_sum($cart);
        $cartRevision = Session::cartRevision();
        $csrf = Session::csrfToken();
        Session::close();

        Response::success([
            'user' => $user,
            'csrf_token' => $csrf,
            'cart_count' => $cartCount,
            'cart_revision' => $cartRevision,
        ]);
    }

    public function register(Request $request): void
    {
        AuthMiddleware::requireCsrf($request);

        $name = Validator::requireString($request->body, 'name', 2, 100);
        $email = Validator::requireEmail($request->body, 'email');
        $password = Validator::requirePassword($request->body, 'password', 8);
        $pin = null;
        if (array_key_exists('pin', $request->body) && $request->body['pin'] !== '' && $request->body['pin'] !== null) {
            $pin = Validator::requirePin($request->body, 'pin');
        }

        $data = $this->authService->register($name, $email, $password, $request->ip, $pin);
        Session::close();

        Response::success($data, 201);
    }

    public function login(Request $request): void
    {
        AuthMiddleware::requireCsrf($request);

        $email = Validator::requireEmail($request->body, 'email');
        $password = Validator::requirePassword($request->body, 'password', 1);

        $data = $this->authService->login($email, $password, $request->ip);
        Session::close();

        Response::success($data, 200);
    }

    public function logout(Request $request): void
    {
        AuthMiddleware::requireCsrf($request);
        $user = AuthMiddleware::requireAuth($this->pdo);

        $this->authService->logout($user['id'], $request->ip);
        Response::noContent();
    }

    public function me(Request $request): void
    {
        $user = AuthMiddleware::requireAuth($this->pdo);
        Session::close();

        Response::success($user);
    }

    public function updateMe(Request $request): void
    {
        AuthMiddleware::requireCsrf($request);
        $user = AuthMiddleware::requireAuth($this->pdo);
        Session::close();

        $name = Validator::requireString($request->body, 'name', 2, 100);
        $currentPassword = null;
        $newPassword = null;
        if (!empty($request->body['new_password'])) {
            $currentPassword = Validator::requirePassword($request->body, 'current_password', 1);
            $newPassword = Validator::requirePassword($request->body, 'new_password', 8);
        }

        $updated = $this->authService->updateProfile($user['id'], $name, $currentPassword, $newPassword, $request->ip);
        Response::success($updated);
    }
}
