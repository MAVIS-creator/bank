<?php

declare(strict_types=1);

namespace CampusCart\Services;

use CampusCart\Core\ApiException;
use CampusCart\Core\AuditLogger;
use CampusCart\Core\Database;
use PDO;

final class ProductService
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
    public function listPublic(string $q, string $category, int $page, int $limit): array
    {
        return $this->queryProducts($q, $category, 'active', $page, $limit);
    }

    /**
     * @return array<string, mixed>
     */
    public function listAdmin(string $q, string $category, string $status, int $page, int $limit): array
    {
        return $this->queryProducts($q, $category, $status, $page, $limit);
    }

    /**
     * @return array<string, mixed>
     */
    public function getPublic(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.category_id, c.name AS category, p.name, p.description,
                    p.price_kobo, p.stock, p.icon, p.image_path, p.is_active, p.created_at, p.updated_at
             FROM products p
             INNER JOIN categories c ON c.id = p.category_id
             WHERE p.id = ? AND p.is_active = 1
             LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiException(404, 'PRODUCT_NOT_FOUND', 'Product not found.');
        }
        return $this->formatProduct($row);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCategories(): array
    {
        $stmt = $this->pdo->query(
            'SELECT c.id, c.name, c.slug, COUNT(p.id) AS product_count
             FROM categories c
             INNER JOIN products p ON p.category_id = c.id AND p.is_active = 1
             GROUP BY c.id, c.name, c.slug
             ORDER BY c.name ASC'
        );
        $rows = $stmt->fetchAll();

        return array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'slug' => (string) $r['slug'],
            'product_count' => (int) $r['product_count'],
        ], $rows);
    }

    /**
     * @return array<string, mixed>
     */
    public function create(
        string $name,
        string $description,
        string $categoryName,
        int $priceKobo,
        int $stock,
        string $icon,
        int $adminId,
        string $ip
    ): array {
        $productId = Database::transaction($this->pdo, function (PDO $pdo) use (
            $name,
            $description,
            $categoryName,
            $priceKobo,
            $stock,
            $icon,
            $adminId,
            $ip
        ): int {
            $categoryId = $this->findOrCreateCategory($pdo, $categoryName);
            $stmt = $pdo->prepare(
                'INSERT INTO products (category_id, name, description, price_kobo, stock, icon, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, 1)'
            );
            $stmt->execute([$categoryId, $name, $description, $priceKobo, $stock, $icon]);
            $id = (int) $pdo->lastInsertId();

            AuditLogger::log($pdo, $adminId, 'product_created', 'product', $id, [
                'name' => $name,
                'category' => $categoryName,
                'price_kobo' => $priceKobo,
                'stock' => $stock,
            ], $ip);

            return $id;
        });

        return $this->getByIdAny($productId);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public function update(int $id, array $fields, int $adminId, string $ip): array
    {
        $existing = $this->getByIdAny($id);

        Database::transaction($this->pdo, function (PDO $pdo) use ($id, $fields, $existing, $adminId, $ip): void {
            $categoryId = $existing['category_id'];
            if (isset($fields['category'])) {
                $categoryId = $this->findOrCreateCategory($pdo, (string) $fields['category']);
            }

            $name = array_key_exists('name', $fields) ? (string) $fields['name'] : $existing['name'];
            $description = array_key_exists('description', $fields) ? (string) $fields['description'] : $existing['description'];
            $priceKobo = array_key_exists('price_kobo', $fields) ? (int) $fields['price_kobo'] : $existing['price_kobo'];
            $icon = array_key_exists('icon', $fields) ? (string) $fields['icon'] : $existing['icon'];
            $isActive = array_key_exists('is_active', $fields) ? ((bool) $fields['is_active'] ? 1 : 0) : ($existing['is_active'] ? 1 : 0);

            $stmt = $pdo->prepare(
                'UPDATE products
                 SET category_id = ?, name = ?, description = ?, price_kobo = ?, icon = ?, is_active = ?
                 WHERE id = ?'
            );
            $stmt->execute([$categoryId, $name, $description, $priceKobo, $icon, $isActive, $id]);

            AuditLogger::log($pdo, $adminId, 'product_updated', 'product', $id, [
                'changes' => array_keys($fields),
                'price_kobo' => $priceKobo,
                'is_active' => (bool) $isActive,
            ], $ip);
        });

        return $this->getByIdAny($id);
    }

    /**
     * Atomic stock adjustment with InnoDB row lock preventing negative stock.
     *
     * @return array<string, mixed>
     */
    public function adjustStock(int $id, int $delta, int $adminId, string $ip): array
    {
        if ($delta === 0) {
            throw new ApiException(422, 'VALIDATION_ERROR', 'Stock adjustment delta must be a non-zero integer.');
        }

        Database::transaction($this->pdo, function (PDO $pdo) use ($id, $delta, $adminId, $ip): void {
            $lockStmt = $pdo->prepare('SELECT id, name, stock FROM products WHERE id = ? FOR UPDATE');
            $lockStmt->execute([$id]);
            $row = $lockStmt->fetch();
            if (!$row) {
                throw new ApiException(404, 'PRODUCT_NOT_FOUND', 'Product not found.');
            }

            $currentStock = (int) $row['stock'];
            $newStock = $currentStock + $delta;
            if ($newStock < 0) {
                throw new ApiException(
                    409,
                    'INVALID_STOCK_ADJUSTMENT',
                    "Stock cannot be reduced below 0 (current stock: {$currentStock}, requested delta: {$delta}).",
                    ['current_stock' => $currentStock, 'delta' => $delta]
                );
            }

            $upd = $pdo->prepare('UPDATE products SET stock = ? WHERE id = ?');
            $upd->execute([$newStock, $id]);

            AuditLogger::log($pdo, $adminId, 'stock_adjusted', 'product', $id, [
                'product_name' => (string) $row['name'],
                'before' => $currentStock,
                'delta' => $delta,
                'after' => $newStock,
            ], $ip);
        });

        return $this->getByIdAny($id);
    }

    /**
     * Soft-deactivate product rather than deleting historical order references.
     *
     * @return array<string, mixed>
     */
    public function deactivate(int $id, int $adminId, string $ip): array
    {
        $existing = $this->getByIdAny($id);

        $stmt = $this->pdo->prepare('UPDATE products SET is_active = 0 WHERE id = ?');
        $stmt->execute([$id]);

        AuditLogger::log($this->pdo, $adminId, 'product_deactivated', 'product', $id, [
            'name' => $existing['name'],
        ], $ip);

        return $this->getByIdAny($id);
    }

    /**
     * Handles local offline product image uploads (PNG/JPEG/WEBP, max 2MB).
     *
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    public function uploadImage(int $id, array $file, int $adminId, string $ip): array
    {
        $existing = $this->getByIdAny($id);

        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new ApiException(422, 'UPLOAD_FAILED', 'Image file upload failed or was missing.');
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > 2 * 1024 * 1024) {
            throw new ApiException(422, 'INVALID_IMAGE_SIZE', 'Image must be between 1 byte and 2 MB.');
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_file($tmpPath)) {
            throw new ApiException(422, 'UPLOAD_FAILED', 'Uploaded file is not accessible.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmpPath);
        $allowed = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        if (!isset($allowed[$mime])) {
            throw new ApiException(422, 'INVALID_IMAGE_TYPE', 'Only JPEG, PNG, and WEBP images are supported.');
        }

        $uploadsDir = (string) $this->config['app']['uploads_dir'];
        if (!is_dir($uploadsDir) && !mkdir($uploadsDir, 0755, true) && !is_dir($uploadsDir)) {
            throw new ApiException(500, 'STORAGE_ERROR', 'Unable to initialize image upload directory.');
        }

        $filename = sprintf('product_%d_%s.%s', $id, bin2hex(random_bytes(8)), $allowed[$mime]);
        $destPath = $uploadsDir . '/' . $filename;
        $relativePath = 'uploads/products/' . $filename;

        $moved = is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $destPath) : rename($tmpPath, $destPath);
        if (!$moved) {
            throw new ApiException(500, 'STORAGE_ERROR', 'Unable to save uploaded image.');
        }

        $stmt = $this->pdo->prepare('UPDATE products SET image_path = ? WHERE id = ?');
        $stmt->execute([$relativePath, $id]);

        // Clean up previous uploaded image if replaced
        if (!empty($existing['image_url']) && str_starts_with((string) $existing['image_url'], 'uploads/products/')) {
            $oldFile = (string) $this->config['app']['public_dir'] . '/' . $existing['image_url'];
            if (is_file($oldFile) && realpath($oldFile) !== realpath($destPath)) {
                @unlink($oldFile);
            }
        }

        AuditLogger::log($this->pdo, $adminId, 'product_image_uploaded', 'product', $id, [
            'image_path' => $relativePath,
        ], $ip);

        return $this->getByIdAny($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function getByIdAny(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.category_id, c.name AS category, p.name, p.description,
                    p.price_kobo, p.stock, p.icon, p.image_path, p.is_active, p.created_at, p.updated_at
             FROM products p
             INNER JOIN categories c ON c.id = p.category_id
             WHERE p.id = ?
             LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new ApiException(404, 'PRODUCT_NOT_FOUND', 'Product not found.');
        }
        return $this->formatProduct($row);
    }

    /**
     * @return array<string, mixed>
     */
    private function queryProducts(string $q, string $category, string $status, int $page, int $limit): array
    {
        $where = [];
        $params = [];

        if ($status === 'active') {
            $where[] = 'p.is_active = 1';
        } elseif ($status === 'inactive') {
            $where[] = 'p.is_active = 0';
        }

        if ($q !== '') {
            $where[] = '(p.name LIKE ? OR p.description LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
        }

        if ($category !== '' && strcasecmp($category, 'All') !== 0) {
            $where[] = '(c.name = ? OR c.slug = ?)';
            $params[] = $category;
            $params[] = strtolower($category);
        }

        $whereSql = $where !== [] ? 'WHERE ' . implode(' AND ', $where) : '';

        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM products p INNER JOIN categories c ON c.id = p.category_id {$whereSql}"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $limit;
        $sql = "SELECT p.id, p.category_id, c.name AS category, p.name, p.description,
                       p.price_kobo, p.stock, p.icon, p.image_path, p.is_active, p.created_at, p.updated_at
                FROM products p
                INNER JOIN categories c ON c.id = p.category_id
                {$whereSql}
                ORDER BY p.id ASC
                LIMIT ? OFFSET ?";

        $stmt = $this->pdo->prepare($sql);
        $bindIdx = 1;
        foreach ($params as $val) {
            $stmt->bindValue($bindIdx++, $val, PDO::PARAM_STR);
        }
        $stmt->bindValue($bindIdx++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($bindIdx, $offset, PDO::PARAM_INT);
        $stmt->execute();

        $items = array_map(fn(array $row): array => $this->formatProduct($row), $stmt->fetchAll());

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

    private function findOrCreateCategory(PDO $pdo, string $name): int
    {
        $cleanName = trim($name);
        $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $cleanName), '-'));
        if ($slug === '') {
            $slug = 'category-' . bin2hex(random_bytes(4));
        }

        $stmt = $pdo->prepare('SELECT id FROM categories WHERE name = ? OR slug = ? LIMIT 1');
        $stmt->execute([$cleanName, $slug]);
        $existingId = $stmt->fetchColumn();
        if ($existingId !== false) {
            return (int) $existingId;
        }

        $ins = $pdo->prepare('INSERT INTO categories (name, slug) VALUES (?, ?)');
        $ins->execute([$cleanName, $slug]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatProduct(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'category_id' => (int) $row['category_id'],
            'category' => (string) $row['category'],
            'name' => (string) $row['name'],
            'description' => (string) $row['description'],
            'price_kobo' => (int) $row['price_kobo'],
            'stock' => (int) $row['stock'],
            'icon' => (string) ($row['icon'] ?: '📦'),
            'image_url' => $row['image_path'] !== null ? (string) $row['image_path'] : null,
            'is_active' => (int) $row['is_active'] === 1,
            'created_at' => Database::toIsoUtc((string) $row['created_at']),
            'updated_at' => Database::toIsoUtc((string) $row['updated_at']),
        ];
    }
}
