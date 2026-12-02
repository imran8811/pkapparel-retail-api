<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * Carts and their lines (one per colour and size). A customer has one cart; a guest's cart is found by the token of
 * their cart cookie, of which only the SHA-256 hash is stored.
 */
final class Cart
{
    public function __construct(private readonly Database $db)
    {
    }

    public function idForCustomer(int $customerId): ?int
    {
        $id = $this->db->fetchValue('SELECT id FROM carts WHERE customer_id = ?', [$customerId]);

        return $id === null ? null : (int) $id;
    }

    public function idForToken(string $token): ?int
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }
        $id = $this->db->fetchValue('SELECT id FROM carts WHERE token_hash = ? AND customer_id IS NULL', [hash('sha256', $token)]);

        return $id === null ? null : (int) $id;
    }

    public function createForCustomer(int $customerId): int
    {
        return $this->db->insert('carts', ['customer_id' => $customerId]);
    }

    /** @return array{id: int, token: string} A new guest cart and the token for its cookie. */
    public function createGuest(): array
    {
        $token = bin2hex(random_bytes(32));

        return ['id' => $this->db->insert('carts', ['token_hash' => hash('sha256', $token)]), 'token' => $token];
    }

    /** The discount code typed in the cart, as typed (checked each time the cart is shown). */
    public function discountCode(int $cartId): ?string
    {
        $code = $this->db->fetchValue('SELECT discount_code FROM carts WHERE id = ?', [$cartId]);

        return $code === null || $code === '' ? null : (string) $code;
    }

    public function setDiscountCode(int $cartId, ?string $code): void
    {
        $this->db->execute('UPDATE carts SET discount_code = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$code, $cartId]);
    }

    /**
     * The cart's lines with what the shop knows about each: the product, colour, size, stock and first photo.
     * price_paisa is what the customer pays (the sale price while the product is on sale).
     *
     * @return list<array<string, mixed>>
     */
    public function lines(int $cartId): array
    {
        return $this->db->fetchAll(
            'SELECT ci.id, ci.variant_id, ci.quantity, v.size, v.stock, c.name AS color_name, c.slug AS color_slug, c.is_active AS color_active,
                p.id AS product_id, p.slug AS product_slug, p.name AS product_name, p.status AS product_status, p.sizes AS product_sizes,
                COALESCE(p.sale_price_paisa, p.price_paisa) AS price_paisa, p.price_paisa AS regular_price_paisa, p.sale_price_paisa IS NOT NULL AS on_sale,
                (SELECT i.path FROM product_images i WHERE i.color_id = c.id ORDER BY i.sort_order, i.id LIMIT 1) AS image_path,
                (SELECT i.alt FROM product_images i WHERE i.color_id = c.id ORDER BY i.sort_order, i.id LIMIT 1) AS image_alt
             FROM cart_items ci
             JOIN variants v ON v.id = ci.variant_id
             JOIN product_colors c ON c.id = v.color_id
             JOIN products p ON p.id = v.product_id
             WHERE ci.cart_id = ?
             ORDER BY ci.id',
            [$cartId],
        );
    }

    public function quantityOf(int $cartId, int $variantId): int
    {
        return (int) $this->db->fetchValue('SELECT quantity FROM cart_items WHERE cart_id = ? AND variant_id = ?', [$cartId, $variantId]);
    }

    /** @return array{id: int, variant_id: int, quantity: int}|null A line of this cart. */
    public function findLine(int $cartId, int $lineId): ?array
    {
        $row = $this->db->fetch('SELECT id, variant_id, quantity FROM cart_items WHERE id = ? AND cart_id = ?', [$lineId, $cartId]);

        return $row === null ? null : ['id' => (int) $row['id'], 'variant_id' => (int) $row['variant_id'], 'quantity' => (int) $row['quantity']];
    }

    /** Sets a line's quantity, adding the line when the cart does not have it yet. */
    public function setQuantity(int $cartId, int $variantId, int $quantity): void
    {
        $this->db->execute(
            'INSERT INTO cart_items (cart_id, variant_id, quantity) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)',
            [$cartId, $variantId, $quantity],
        );
        $this->touch($cartId);
    }

    public function removeLine(int $cartId, int $lineId): void
    {
        $this->db->execute('DELETE FROM cart_items WHERE id = ? AND cart_id = ?', [$lineId, $cartId]);
        $this->touch($cartId);
    }

    public function delete(int $cartId): void
    {
        $this->db->execute('DELETE FROM carts WHERE id = ?', [$cartId]);
    }

    /** Marks the cart as used, so old guest carts can be told apart and cleared later. */
    private function touch(int $cartId): void
    {
        $this->db->execute('UPDATE carts SET updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$cartId]);
    }
}
