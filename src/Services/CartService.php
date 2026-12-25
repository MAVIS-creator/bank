<?php

declare(strict_types=1);

namespace CampusCart\Services;

use CampusCart\Core\ApiException;
use CampusCart\Core\Session;
use PDO;

final class CartService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Hydrates the session cart with authoritative database prices and live stock.
     *
     * @return array<string, mixed>
     */
    public function getSnapshot(): array
    {
        $rawCart = Session::getCart();
        $revision = Session::cartRevision();

        if ($rawCart === []) {
            return [
                'items' => [],
                'total_kobo' => 0,
                'item_count' => 0,
                'cart_revision' => $revision,
                'is_valid' => true,
                'warnings' => [],
            ];
        }

        $ids = array_keys($rawCart);
        sort($ids, SORT_NUMERIC);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $stmt = $this->pdo->prepare(
            "SELECT p.id, p.name, c.name AS category, p.price_kobo, p.stock, p.icon, p.image_path, p.is_active
             FROM products p
             INNER JOIN categories c ON c.id = p.category_id
             WHERE p.id IN ({$placeholders})"
        );
        $stmt->execute($ids);

        $productsById = [];
        foreach ($stmt->fetchAll() as $row) {
            $productsById[(int) $row['id']] = $row;
        }

        $items = [];
        $warnings = [];
        $totalKobo = 0;
        $itemCount = 0;

        foreach ($rawCart as $productId => $qty) {
            $row = $productsById[$productId] ?? null;
            if (!$row) {
                $warnings[] = [
                    'product_id' => $productId,
                    'code' => 'PRODUCT_REMOVED',
                    'message' => 'A product in your cart is no longer available.',
                ];
                continue;
            }

            $priceKobo = (int) $row['price_kobo'];
            $stock = (int) $row['stock'];
            $isActive = (int) $row['is_active'] === 1;
            $lineTotal = $priceKobo * $qty;

            if (!$isActive) {
                $warnings[] = [
                    'product_id' => $productId,
                    'code' => 'PRODUCT_INACTIVE',
                    'message' => "{$row['name']} is currently unavailable.",
                ];
            } elseif ($stock < $qty) {
                $warnings[] = [
                    'product_id' => $productId,
                    'code' => 'INSUFFICIENT_STOCK',
                    'message' => $stock === 0
                        ? "{$row['name']} is now out of stock."
                        : "Only {$stock} unit(s) of {$row['name']} remain in stock.",
                ];
            }

            $items[] = [
                'product_id' => $productId,
                'name' => (string) $row['name'],
                'category' => (string) $row['category'],
                'icon' => (string) ($row['icon'] ?: '📦'),
                'image_url' => $row['image_path'] !== null ? (string) $row['image_path'] : null,
                'quantity' => $qty,
                'price_kobo' => $priceKobo,
                'line_total_kobo' => $lineTotal,
                'available_stock' => $stock,
                'is_active' => $isActive,
            ];

            $totalKobo += $lineTotal;
            $itemCount += $qty;
        }

        return [
            'items' => $items,
            'total_kobo' => $totalKobo,
            'item_count' => $itemCount,
            'cart_revision' => $revision,
            'is_valid' => $warnings === [],
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function addItem(int $productId, int $quantity): array
    {
        $product = $this->fetchActiveProduct($productId);
        $cart = Session::getCart();
        $newQty = ($cart[$productId] ?? 0) + $quantity;

        if ($newQty > (int) $product['stock']) {
            throw new ApiException(
                409,
                'OUT_OF_STOCK',
                (int) $product['stock'] === 0
                    ? "{$product['name']} is out of stock."
                    : "Only {$product['stock']} unit(s) of {$product['name']} available.",
                [
                    'product_id' => $productId,
                    'available_stock' => (int) $product['stock'],
                    'requested_quantity' => $newQty,
                ]
            );
        }

        $cart[$productId] = $newQty;
        Session::setCart($cart);

        return $this->getSnapshot();
    }

    /**
     * @return array<string, mixed>
     */
    public function updateItemQuantity(int $productId, int $quantity): array
    {
        $product = $this->fetchActiveProduct($productId);

        if ($quantity > (int) $product['stock']) {
            throw new ApiException(
                409,
                'OUT_OF_STOCK',
                (int) $product['stock'] === 0
                    ? "{$product['name']} is out of stock."
                    : "Only {$product['stock']} unit(s) of {$product['name']} available.",
                [
                    'product_id' => $productId,
                    'available_stock' => (int) $product['stock'],
                    'requested_quantity' => $quantity,
                ]
            );
        }

        $cart = Session::getCart();
        $cart[$productId] = $quantity;
        Session::setCart($cart);

        return $this->getSnapshot();
    }

    /**
     * @return array<string, mixed>
     */
    public function removeItem(int $productId): array
    {
        $cart = Session::getCart();
        unset($cart[$productId]);
        Session::setCart($cart);

        return $this->getSnapshot();
    }

    /**
     * @return array<string, mixed>
     */
    public function clear(): array
    {
        Session::setCart([]);
        return $this->getSnapshot();
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchActiveProduct(int $productId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, stock, is_active FROM products WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$productId]);
        $row = $stmt->fetch();

        if (!$row || (int) $row['is_active'] !== 1) {
            throw new ApiException(404, 'PRODUCT_NOT_FOUND', 'Product not found or unavailable.');
        }

        return $row;
    }
}
