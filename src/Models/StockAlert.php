<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/** "Email me when it's back": requests for a sold-out size of a colour, emailed once when it is in stock again. */
final class StockAlert
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Adds a request, unless this address already waits for this size. */
    public function request(int $variantId, string $email, ?int $customerId): void
    {
        $email = Customer::normaliseEmail($email);
        $waiting = $this->db->fetchValue("SELECT id FROM stock_alerts WHERE variant_id = ? AND email = ? AND status = 'waiting'", [$variantId, $email]);
        if ($waiting === null) {
            $this->db->insert('stock_alerts', ['variant_id' => $variantId, 'email' => $email, 'customer_id' => $customerId]);
        }
    }

    /**
     * Requests whose size is in stock again and in the shop, oldest first, with what to tell the customer.
     *
     * @return list<array<string, mixed>>
     */
    public function ready(int $limit): array
    {
        return $this->db->fetchAll(
            "SELECT a.id, a.email, v.size, c.name AS color_name, c.slug AS color_slug, p.name AS product_name, p.slug AS product_slug,
                COALESCE(p.sale_price_paisa, p.price_paisa) AS price_paisa,
                (SELECT i.path FROM product_images i WHERE i.color_id = c.id ORDER BY i.sort_order, i.id LIMIT 1) AS image_path
             FROM stock_alerts a
             JOIN variants v ON v.id = a.variant_id
             JOIN product_colors c ON c.id = v.color_id
             JOIN products p ON p.id = v.product_id
             WHERE a.status = 'waiting' AND v.stock > 0 AND p.status = 'active' AND c.is_active = 1
               AND JSON_CONTAINS(p.sizes, JSON_QUOTE(v.size))
               AND EXISTS (SELECT 1 FROM product_images i WHERE i.color_id = c.id)
             ORDER BY a.id LIMIT " . $limit,
        );
    }

    public function markSent(int $id): void
    {
        $this->db->execute("UPDATE stock_alerts SET status = 'sent', sent_at = UTC_TIMESTAMP() WHERE id = ?", [$id]);
    }

    /**
     * The sizes customers wait for most (for the reports).
     *
     * @return list<array{product_id: int, product_name: string, color: string, size: string, waiting: int}>
     */
    public function mostWanted(int $limit): array
    {
        return array_map(static fn (array $row): array => [
            'product_id' => (int) $row['product_id'],
            'product_name' => (string) $row['product_name'],
            'color' => (string) $row['color'],
            'size' => (string) $row['size'],
            'waiting' => (int) $row['waiting'],
        ], $this->db->fetchAll(
            "SELECT p.id AS product_id, p.name AS product_name, c.name AS color, v.size, COUNT(*) AS waiting
             FROM stock_alerts a JOIN variants v ON v.id = a.variant_id JOIN product_colors c ON c.id = v.color_id JOIN products p ON p.id = v.product_id
             WHERE a.status = 'waiting' GROUP BY p.id, p.name, c.id, c.name, v.size ORDER BY waiting DESC, p.name LIMIT " . $limit,
        ));
    }
}
