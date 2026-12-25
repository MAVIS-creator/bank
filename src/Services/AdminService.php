<?php

declare(strict_types=1);

namespace CampusCart\Services;

use CampusCart\Core\Database;
use PDO;

final class AdminService
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly array $config
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboard(): array
    {
        $threshold = (int) ($this->config['inventory']['low_stock_threshold'] ?? 3);

        $customerCount = (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'customer'")->fetchColumn();
        $productCount = (int) $this->pdo->query('SELECT COUNT(*) FROM products')->fetchColumn();
        $activeProductCount = (int) $this->pdo->query('SELECT COUNT(*) FROM products WHERE is_active = 1')->fetchColumn();
        $orderCount = (int) $this->pdo->query("SELECT COUNT(*) FROM orders WHERE status = 'paid'")->fetchColumn();
        $salesKobo = (int) $this->pdo->query("SELECT COALESCE(SUM(total_kobo), 0) FROM orders WHERE status = 'paid'")->fetchColumn();
        $totalWalletKobo = (int) $this->pdo->query('SELECT COALESCE(SUM(balance_kobo), 0) FROM wallets')->fetchColumn();

        $lowStmt = $this->pdo->prepare(
            'SELECT p.id, p.name, c.name AS category, p.stock, p.price_kobo
             FROM products p
             INNER JOIN categories c ON c.id = p.category_id
             WHERE p.is_active = 1 AND p.stock <= ?
             ORDER BY p.stock ASC, p.id ASC'
        );
        $lowStmt->execute([$threshold]);
        $lowStockProducts = array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'category' => (string) $r['category'],
            'stock' => (int) $r['stock'],
            'price_kobo' => (int) $r['price_kobo'],
        ], $lowStmt->fetchAll());

        // Top selling products report
        $topStmt = $this->pdo->query(
            "SELECT oi.product_id, oi.product_name, SUM(oi.quantity) AS units_sold, SUM(oi.line_total_kobo) AS revenue_kobo
             FROM order_items oi
             INNER JOIN orders o ON o.id = oi.order_id AND o.status = 'paid'
             GROUP BY oi.product_id, oi.product_name
             ORDER BY revenue_kobo DESC
             LIMIT 10"
        );
        $topProducts = array_map(static fn(array $r): array => [
            'product_id' => (int) $r['product_id'],
            'product_name' => (string) $r['product_name'],
            'units_sold' => (int) $r['units_sold'],
            'revenue_kobo' => (int) $r['revenue_kobo'],
        ], $topStmt->fetchAll());

        return [
            'customer_count' => $customerCount,
            'product_count' => $productCount,
            'active_product_count' => $activeProductCount,
            'order_count' => $orderCount,
            'sales_kobo' => $salesKobo,
            'total_wallet_balance_kobo' => $totalWalletKobo,
            'low_stock_threshold' => $threshold,
            'low_stock_count' => count($lowStockProducts),
            'low_stock_products' => $lowStockProducts,
            'top_products' => $topProducts,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listCustomers(int $page, int $limit, string $q = ''): array
    {
        $where = ["u.role = 'customer'"];
        $params = [];
        if ($q !== '') {
            $where[] = '(u.name LIKE ? OR u.email LIKE ? OR w.account_number LIKE ?)';
            $like = '%' . $q . '%';
            $params = [$like, $like, $like];
        }
        $whereSql = 'WHERE ' . implode(' AND ', $where);

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM users u LEFT JOIN wallets w ON w.user_id = u.id {$whereSql}"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $stmt = $this->pdo->prepare(
            "SELECT u.id, u.name, u.email, u.is_active, u.created_at,
                    w.account_number, COALESCE(w.balance_kobo, 0) AS balance_kobo,
                    (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id AND o.status = 'paid') AS order_count,
                    (SELECT COALESCE(SUM(o.total_kobo), 0) FROM orders o WHERE o.user_id = u.id AND o.status = 'paid') AS total_spent_kobo
             FROM users u
             LEFT JOIN wallets w ON w.user_id = u.id
             {$whereSql}
             ORDER BY u.id DESC
             LIMIT ? OFFSET ?"
        );
        $idx = 1;
        foreach ($params as $val) {
            $stmt->bindValue($idx++, $val, PDO::PARAM_STR);
        }
        $stmt->bindValue($idx++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($idx, $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'email' => (string) $r['email'],
            'is_active' => (int) $r['is_active'] === 1,
            'account_number' => $r['account_number'] !== null ? (string) $r['account_number'] : null,
            'balance_kobo' => (int) $r['balance_kobo'],
            'order_count' => (int) $r['order_count'],
            'total_spent_kobo' => (int) $r['total_spent_kobo'],
            'created_at' => Database::toIsoUtc((string) $r['created_at']),
        ], $stmt->fetchAll());

        return [
            'items' => $items,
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
    public function listTransactions(int $page, int $limit, string $type = ''): array
    {
        $whereSql = '';
        $params = [];
        if (in_array($type, ['credit', 'debit'], true)) {
            $whereSql = 'WHERE wt.type = ?';
            $params[] = $type;
        }

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM wallet_transactions wt {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $stmt = $this->pdo->prepare(
            "SELECT wt.id, wt.order_id, wt.reference, wt.type, wt.category, wt.amount_kobo,
                    wt.balance_after_kobo, wt.description, wt.created_at,
                    u.name AS customer_name, u.email AS customer_email, w.account_number
             FROM wallet_transactions wt
             INNER JOIN users u ON u.id = wt.user_id
             INNER JOIN wallets w ON w.id = wt.wallet_id
             {$whereSql}
             ORDER BY wt.id DESC
             LIMIT ? OFFSET ?"
        );
        $idx = 1;
        foreach ($params as $val) {
            $stmt->bindValue($idx++, $val, PDO::PARAM_STR);
        }
        $stmt->bindValue($idx++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($idx, $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'order_id' => $r['order_id'] !== null ? (int) $r['order_id'] : null,
            'reference' => (string) $r['reference'],
            'type' => (string) $r['type'],
            'category' => (string) $r['category'],
            'amount_kobo' => (int) $r['amount_kobo'],
            'balance_after_kobo' => (int) $r['balance_after_kobo'],
            'description' => (string) $r['description'],
            'customer_name' => (string) $r['customer_name'],
            'customer_email' => (string) $r['customer_email'],
            'account_number' => (string) $r['account_number'],
            'created_at' => Database::toIsoUtc((string) $r['created_at']),
        ], $stmt->fetchAll());

        return [
            'items' => $items,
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
    public function listAuditLogs(int $page, int $limit, string $action = ''): array
    {
        $whereSql = '';
        $params = [];
        if ($action !== '') {
            $whereSql = 'WHERE al.action = ?';
            $params[] = $action;
        }

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM audit_logs al {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $stmt = $this->pdo->prepare(
            "SELECT al.id, al.action, al.entity_type, al.entity_id, al.details_json, al.ip_address, al.created_at,
                    u.name AS actor_name, u.email AS actor_email, u.role AS actor_role
             FROM audit_logs al
             LEFT JOIN users u ON u.id = al.actor_user_id
             {$whereSql}
             ORDER BY al.id DESC
             LIMIT ? OFFSET ?"
        );
        $idx = 1;
        foreach ($params as $val) {
            $stmt->bindValue($idx++, $val, PDO::PARAM_STR);
        }
        $stmt->bindValue($idx++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($idx, $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'action' => (string) $r['action'],
            'entity_type' => (string) $r['entity_type'],
            'entity_id' => $r['entity_id'] !== null ? (int) $r['entity_id'] : null,
            'details' => $r['details_json'] !== null ? json_decode((string) $r['details_json'], true) : null,
            'ip_address' => $r['ip_address'] !== null ? (string) $r['ip_address'] : null,
            'actor' => $r['actor_email'] !== null ? [
                'name' => (string) $r['actor_name'],
                'email' => (string) $r['actor_email'],
                'role' => (string) $r['actor_role'],
            ] : null,
            'created_at' => Database::toIsoUtc((string) $r['created_at']),
        ], $stmt->fetchAll());

        return [
            'items' => $items,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int) max(1, (int) ceil($total / $limit)),
            ],
        ];
    }
}
