<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/** Customers' wishlists (owner decision 2026-12-02: accounts only). */
final class Wishlist
{
    public const MAX_ITEMS = 200;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<int> The saved products, the latest first. */
    public function productIds(int $customerId): array
    {
        return array_map('intval', array_column($this->db->fetchAll(
            'SELECT product_id FROM wishlist_items WHERE customer_id = ? ORDER BY created_at DESC, product_id DESC',
            [$customerId],
        ), 'product_id'));
    }

    /** @return list<string> The slugs of the saved products (for the hearts on the shop's pages). */
    public function slugs(int $customerId): array
    {
        return array_map('strval', array_column($this->db->fetchAll(
            'SELECT p.slug FROM wishlist_items w JOIN products p ON p.id = w.product_id WHERE w.customer_id = ? ORDER BY w.created_at DESC',
            [$customerId],
        ), 'slug'));
    }

    public function count(int $customerId): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM wishlist_items WHERE customer_id = ?', [$customerId]);
    }

    public function add(int $customerId, int $productId): void
    {
        $this->db->execute('INSERT IGNORE INTO wishlist_items (customer_id, product_id) VALUES (?, ?)', [$customerId, $productId]);
    }

    public function remove(int $customerId, int $productId): void
    {
        $this->db->execute('DELETE FROM wishlist_items WHERE customer_id = ? AND product_id = ?', [$customerId, $productId]);
    }
}
