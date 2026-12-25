<?php

declare(strict_types=1);

namespace CampusCart\Services;

use CampusCart\Core\ApiException;
use CampusCart\Core\Database;
use PDO;

final class OrderService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function listForCustomer(int $userId, int $page, int $limit): array
    {
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM orders WHERE user_id = ?');
        $countStmt->execute([$userId]);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $stmt = $this->pdo->prepare(
            'SELECT o.id, o.order_ref, o.payment_ref, o.total_kobo, o.status, o.created_at
             FROM orders o
             WHERE o.user_id = ?
             ORDER BY o.id DESC
             LIMIT ? OFFSET ?'
        );
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->bindValue(3, $offset, PDO::PARAM_INT);
        $stmt->execute();

        $orders = $stmt->fetchAll();
        $itemsByOrder = $this->loadItemsForOrders(array_map(static fn(array $r): int => (int) $r['id'], $orders));

        $formatted = array_map(static fn(array $o): array => [
            'id' => (int) $o['id'],
            'order_ref' => (string) $o['order_ref'],
            'payment_ref' => (string) $o['payment_ref'],
            'total_kobo' => (int) $o['total_kobo'],
            'status' => (string) $o['status'],
            'created_at' => Database::toIsoUtc((string) $o['created_at']),
            'items' => $itemsByOrder[(int) $o['id']] ?? [],
        ], $orders);

        return [
            'items' => $formatted,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int) max(1, (int) ceil($total / $limit)),
            ],
        ];
    }

    /**
     * Returns an order only if owned by $userId; otherwise returns 404 to prevent order ID enumeration.
     *
     * @return array<string, mixed>
     */
    public function getForCustomer(int $userId, int $orderId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT o.id, o.order_ref, o.payment_ref, o.total_kobo, o.status, o.created_at,
                    u.name AS customer_name, u.email AS customer_email, w.account_number
             FROM orders o
             INNER JOIN users u ON u.id = o.user_id
             LEFT JOIN wallets w ON w.user_id = o.user_id
             WHERE o.id = ? AND o.user_id = ?
             LIMIT 1'
        );
        $stmt->execute([$orderId, $userId]);
        $order = $stmt->fetch();

        if (!$order) {
            throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
        }

        $itemsMap = $this->loadItemsForOrders([$orderId]);

        return [
            'id' => (int) $order['id'],
            'order_ref' => (string) $order['order_ref'],
            'payment_ref' => (string) $order['payment_ref'],
            'total_kobo' => (int) $order['total_kobo'],
            'status' => (string) $order['status'],
            'customer' => [
                'name' => (string) $order['customer_name'],
                'email' => (string) $order['customer_email'],
                'account_number' => $order['account_number'] !== null ? (string) $order['account_number'] : null,
            ],
            'items' => $itemsMap[$orderId] ?? [],
            'created_at' => Database::toIsoUtc((string) $order['created_at']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listForAdmin(int $page, int $limit, string $q = ''): array
    {
        $whereSql = '';
        $params = [];
        if ($q !== '') {
            $whereSql = 'WHERE o.order_ref LIKE ? OR o.payment_ref LIKE ? OR u.name LIKE ? OR u.email LIKE ?';
            $like = '%' . $q . '%';
            $params = [$like, $like, $like, $like];
        }

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM orders o INNER JOIN users u ON u.id = o.user_id {$whereSql}"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $stmt = $this->pdo->prepare(
            "SELECT o.id, o.order_ref, o.payment_ref, o.total_kobo, o.status, o.created_at,
                    u.id AS customer_id, u.name AS customer_name, u.email AS customer_email
             FROM orders o
             INNER JOIN users u ON u.id = o.user_id
             {$whereSql}
             ORDER BY o.id DESC
             LIMIT ? OFFSET ?"
        );
        $idx = 1;
        foreach ($params as $val) {
            $stmt->bindValue($idx++, $val, PDO::PARAM_STR);
        }
        $stmt->bindValue($idx++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($idx, $offset, PDO::PARAM_INT);
        $stmt->execute();

        $orders = $stmt->fetchAll();
        $itemsByOrder = $this->loadItemsForOrders(array_map(static fn(array $r): int => (int) $r['id'], $orders));

        $formatted = array_map(static fn(array $o): array => [
            'id' => (int) $o['id'],
            'order_ref' => (string) $o['order_ref'],
            'payment_ref' => (string) $o['payment_ref'],
            'total_kobo' => (int) $o['total_kobo'],
            'status' => (string) $o['status'],
            'customer' => [
                'id' => (int) $o['customer_id'],
                'name' => (string) $o['customer_name'],
                'email' => (string) $o['customer_email'],
            ],
            'items' => $itemsByOrder[(int) $o['id']] ?? [],
            'created_at' => Database::toIsoUtc((string) $o['created_at']),
        ], $orders);

        return [
            'items' => $formatted,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int) max(1, (int) ceil($total / $limit)),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getForAdmin(int $orderId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT o.id, o.order_ref, o.payment_ref, o.total_kobo, o.status, o.created_at,
                    u.id AS customer_id, u.name AS customer_name, u.email AS customer_email, w.account_number
             FROM orders o
             INNER JOIN users u ON u.id = o.user_id
             LEFT JOIN wallets w ON w.user_id = o.user_id
             WHERE o.id = ?
             LIMIT 1'
        );
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();

        if (!$order) {
            throw new ApiException(404, 'ORDER_NOT_FOUND', 'Order not found.');
        }

        $itemsMap = $this->loadItemsForOrders([$orderId]);

        return [
            'id' => (int) $order['id'],
            'order_ref' => (string) $order['order_ref'],
            'payment_ref' => (string) $order['payment_ref'],
            'total_kobo' => (int) $order['total_kobo'],
            'status' => (string) $order['status'],
            'customer' => [
                'id' => (int) $order['customer_id'],
                'name' => (string) $order['customer_name'],
                'email' => (string) $order['customer_email'],
                'account_number' => $order['account_number'] !== null ? (string) $order['account_number'] : null,
            ],
            'items' => $itemsMap[$orderId] ?? [],
            'created_at' => Database::toIsoUtc((string) $order['created_at']),
        ];
    }

    /**
     * @param array<int, int> $orderIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function loadItemsForOrders(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT order_id, product_id, product_name, unit_price_kobo, quantity, line_total_kobo
             FROM order_items
             WHERE order_id IN ({$placeholders})
             ORDER BY id ASC"
        );
        $stmt->execute($orderIds);

        $grouped = [];
        foreach ($stmt->fetchAll() as $row) {
            $oid = (int) $row['order_id'];
            $grouped[$oid][] = [
                'product_id' => (int) $row['product_id'],
                'product_name' => (string) $row['product_name'],
                'unit_price_kobo' => (int) $row['unit_price_kobo'],
                'quantity' => (int) $row['quantity'],
                'line_total_kobo' => (int) $row['line_total_kobo'],
            ];
        }

        return $grouped;
    }
}
