<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Models\Cart;
use App\Models\Order;

/**
 * Places an order from the cart (owner decisions 2026-12-02): cash on delivery, no confirmation step, the delivery
 * charge from the settings (free with a code, or above an amount), no tax. In one transaction, with the cart's stock
 * and its discount code locked: every line must still be orderable as it is and the code must still apply, the order
 * keeps copies of the lines (each with its share of the discount) and the address, the pieces leave the stock
 * (movements "sold") and the cart is emptied. The emails go out afterwards.
 */
final class OrderService
{
    public function __construct(
        private readonly Database $db,
        private readonly Cart $carts,
        private readonly CartService $cartService,
        private readonly Discounts $discounts,
        private readonly Order $orders,
        private readonly OrderMailer $mailer,
    ) {
    }

    /**
     * @param array{name: string, email: string, phone: string, line1: string, line2: ?string, city: string, postal_code: ?string, note: ?string} $details
     * @return array{id: int, order_no: string, key: string}
     * @throws HttpException 409 when the cart is empty or changed (stock, products) since it was shown, or its discount
     *                       code no longer applies
     */
    public function place(?int $customerId, ?string $guestToken, array $details): array
    {
        $key = bin2hex(random_bytes(16));
        $placed = $this->db->transaction(function () use ($customerId, $guestToken, $details, $key): array {
            $cartId = $this->cartService->find($customerId, $guestToken);
            $lines = $cartId === null ? [] : $this->carts->lines($cartId);
            if ($lines === []) {
                throw new HttpException(409, 'empty_cart', 'Your cart is empty.');
            }

            // Lock the stock of every line, then check each line against it.
            $ids = array_map(static fn (array $line): int => (int) $line['variant_id'], $lines);
            $stock = [];
            foreach ($this->db->fetchAll('SELECT id, stock FROM variants WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') FOR UPDATE', $ids) as $row) {
                $stock[(int) $row['id']] = (int) $row['stock'];
            }
            $items = [];
            $count = 0;
            $subtotal = 0;
            foreach ($lines as $index => $line) {
                $line['stock'] = $stock[(int) $line['variant_id']] ?? 0;
                $lines[$index] = $line;
                if (CartService::lineState($line) !== 'ok') {
                    throw new HttpException(409, 'cart_changed', 'Some items in your cart changed since you added them. Please check your cart.');
                }
                $quantity = (int) $line['quantity'];
                $price = (int) $line['price_paisa'];
                $items[] = [
                    'variant_id' => (int) $line['variant_id'],
                    'product_slug' => (string) $line['product_slug'],
                    'product_name' => (string) $line['product_name'],
                    'color_name' => (string) $line['color_name'],
                    'size' => (string) $line['size'],
                    'image_path' => $line['image_path'],
                    'price_paisa' => $price,
                    'quantity' => $quantity,
                    'line_paisa' => $price * $quantity,
                ];
                $count += $quantity;
                $subtotal += $price * $quantity;
            }

            // The code is checked again, its row locked so a limited code cannot be used more often than allowed.
            $typed = $this->carts->discountCode((int) $cartId);
            $discount = null;
            if ($typed !== null) {
                try {
                    $discount = $this->discounts->apply($typed, CartService::orderable($lines), $details['email'], true);
                } catch (DiscountRejected $rejected) {
                    throw new HttpException(409, 'discount_invalid', "The code {$typed} cannot be used: " . $rejected->getMessage() . ' Remove it from your cart to continue.');
                }
                $shares = Discounts::shares(CartService::orderable($lines), $discount['discount_paisa'], $discount['code']['applies_to_sale']);
                foreach ($items as $index => $item) {
                    $items[$index]['discount_paisa'] = $shares[$index];
                }
            }
            $discountPaisa = $discount['discount_paisa'] ?? 0;
            $delivery = $this->discounts->delivery($subtotal, $discountPaisa, $discount['free_delivery'] ?? false);

            $orderNo = $this->newOrderNo();
            $orderId = $this->orders->create($orderNo, [
                'customer_id' => $customerId,
                'access_key' => $key,
                'status' => 'placed',
                'payment_method' => 'cod',
                'item_count' => $count,
                'subtotal_paisa' => $subtotal,
                'discount_code_id' => $discount['code']['id'] ?? null,
                'discount_code' => $discount['code']['code'] ?? null,
                'discount_paisa' => $discountPaisa,
                'delivery_paisa' => $delivery,
                'total_paisa' => $subtotal - $discountPaisa + $delivery,
            ] + $details, $items);

            foreach ($items as $item) {
                $after = $stock[$item['variant_id']] - $item['quantity'];
                $stock[$item['variant_id']] = $after;
                $this->db->execute('UPDATE variants SET stock = ? WHERE id = ?', [$after, $item['variant_id']]);
                $this->db->insert('stock_movements', [
                    'variant_id' => $item['variant_id'],
                    'change_qty' => -$item['quantity'],
                    'stock_after' => $after,
                    'reason' => 'sold',
                    'order_id' => $orderId,
                ]);
            }
            $this->carts->delete((int) $cartId);
            $this->orders->addEvent($orderId, 'placed', null, null, $customerId !== null);

            return ['id' => $orderId, 'order_no' => $orderNo, 'key' => $key];
        });

        $this->mailer->placed((int) $placed['id']);

        return $placed;
    }

    /** "PK-261202-4821": the date in Pakistan and four random digits. */
    private function newOrderNo(): string
    {
        $date = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Karachi')))->format('ymd');
        do {
            $orderNo = sprintf('PK-%s-%04d', $date, random_int(0, 9999));
        } while ($this->orders->numberTaken($orderNo));

        return $orderNo;
    }
}
