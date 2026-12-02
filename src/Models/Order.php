<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * Orders with copies of what was ordered and where it goes, their steps (order_events) and returns (ReturnRequest).
 * A guest's order is opened with the key from its emailed links; a customer's also from their account.
 */
final class Order
{
    /**
     * placed → packed → shipped → delivered; undelivered: came back from the courier; cancelled.
     * Undelivered and cancelled orders put their pieces back in stock.
     */
    public const STATUSES = ['placed', 'packed', 'shipped', 'delivered', 'undelivered', 'cancelled'];

    /** Days after delivery in which pieces can be returned (owner decision 2026-12-02). */
    public const RETURN_DAYS = 7;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $order the orders row (without id and order_no)
     * @param list<array<string, mixed>> $items order_items rows (without id and order_id)
     */
    public function create(string $orderNo, array $order, array $items): int
    {
        $id = $this->db->insert('orders', ['order_no' => $orderNo] + $order);
        foreach ($items as $item) {
            $this->db->insert('order_items', ['order_id' => $id] + $item);
        }

        return $id;
    }

    public function numberTaken(string $orderNo): bool
    {
        return $this->db->fetchValue('SELECT id FROM orders WHERE order_no = ?', [$orderNo]) !== null;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $lock = false): ?array
    {
        return $this->db->fetch('SELECT * FROM orders WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
    }

    /** @return array<string, mixed>|null */
    public function findByNo(string $orderNo): ?array
    {
        return $this->db->fetch('SELECT * FROM orders WHERE order_no = ?', [$orderNo]);
    }

    /** @return list<array<string, mixed>> */
    public function items(int $orderId): array
    {
        return $this->db->fetchAll('SELECT * FROM order_items WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    /** @param array<string, mixed> $fields */
    public function update(int $id, array $fields): void
    {
        $this->db->update('orders', $fields, ['id' => $id]);
    }

    public function addEvent(int $orderId, string $event, ?string $note = null, ?int $staffId = null, bool $byCustomer = false): void
    {
        $this->db->insert('order_events', [
            'order_id' => $orderId,
            'event' => $event,
            'note' => $note,
            'staff_id' => $staffId,
            'by_customer' => $byCustomer ? 1 : 0,
        ]);
    }

    /** @return list<array{event: string, note: ?string, by: string, created_at: string}> Oldest first; `by`: a staff member's name, "customer" or "". */
    public function events(int $orderId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT e.event, e.note, e.by_customer, s.name AS staff, e.created_at FROM order_events e
             LEFT JOIN staff_users s ON s.id = e.staff_id WHERE e.order_id = ? ORDER BY e.id',
            [$orderId],
        );

        return array_map(static fn (array $row): array => [
            'event' => (string) $row['event'],
            'note' => $row['note'],
            'by' => (int) $row['by_customer'] === 1 ? 'customer' : (string) ($row['staff'] ?? ''),
            'created_at' => self::time($row['created_at']),
        ], $rows);
    }

    /** @return list<array<string, mixed>> A customer's orders, newest first, with the first item's photo. */
    public function forCustomer(int $customerId): array
    {
        return $this->db->fetchAll(
            'SELECT o.*, (SELECT i.image_path FROM order_items i WHERE i.order_id = o.id ORDER BY i.id LIMIT 1) AS image_path
             FROM orders o WHERE o.customer_id = ? ORDER BY o.id DESC',
            [$customerId],
        );
    }

    /**
     * Staff's list, newest first: by status, and searched by order no., name, phone or email.
     *
     * @return list<array<string, mixed>>
     */
    public function adminList(?string $status, ?string $search, int $limit): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($status !== null) {
            $where[] = 'status = ?';
            $params[] = $status;
        }
        if ($search !== null && $search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = '(order_no LIKE ? OR name LIKE ? OR phone LIKE ? OR email LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }

        return $this->db->fetchAll('SELECT * FROM orders WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT ' . $limit, $params);
    }

    /** @return array<string, int> Orders per status. */
    public function countByStatus(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS total FROM orders GROUP BY status') as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /** A guest's orders join the account once its owner proved they own the email address. */
    public function claimForCustomer(int $customerId, string $email): void
    {
        $this->db->execute('UPDATE orders SET customer_id = ? WHERE customer_id IS NULL AND email = ?', [$customerId, Customer::normaliseEmail($email)]);
    }

    /** @param array<string, mixed> $order */
    public static function keyMatches(array $order, string $key): bool
    {
        return preg_match('/^[a-f0-9]{32}$/', $key) === 1 && hash_equals((string) $order['access_key'], $key);
    }

    /**
     * The last day pieces of a delivered order can be returned (Pakistan date), or null before delivery.
     *
     * @param array<string, mixed> $order
     */
    public static function returnDeadline(array $order): ?string
    {
        if ($order['delivered_at'] === null) {
            return null;
        }
        $delivered = new \DateTimeImmutable($order['delivered_at'] . ' UTC');

        return $delivered->setTimezone(new \DateTimeZone('Asia/Karachi'))->modify('+' . self::RETURN_DAYS . ' days')->format('Y-m-d');
    }

    /** @param array<string, mixed> $order */
    public static function returnsOpen(array $order): bool
    {
        $deadline = self::returnDeadline($order);

        return $order['status'] === 'delivered' && $deadline !== null
            && (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Karachi')))->format('Y-m-d') <= $deadline;
    }

    /**
     * An order as the customer sees it.
     *
     * @param array<string, mixed> $order
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $returns ReturnRequest::forOrder()
     * @return array<string, mixed>
     */
    public static function present(array $order, array $items, array $returns = []): array
    {
        // Pieces of each item already in a return that was not rejected.
        $returned = [];
        foreach ($returns as $return) {
            if ($return['status'] !== 'rejected') {
                foreach ($return['items'] as $item) {
                    $returned[$item['order_item_id']] = ($returned[$item['order_item_id']] ?? 0) + $item['quantity'];
                }
            }
        }
        $returnsOpen = self::returnsOpen($order);

        return self::summary($order) + [
            'name' => (string) $order['name'],
            'email' => (string) $order['email'],
            'phone' => (string) $order['phone'],
            'address' => [
                'line1' => (string) $order['line1'],
                'line2' => $order['line2'],
                'city' => (string) $order['city'],
                'postal_code' => $order['postal_code'],
            ],
            'note' => $order['note'],
            'payment_method' => (string) $order['payment_method'],
            'items' => array_map(static fn (array $item): array => [
                'id' => (int) $item['id'],
                'product' => ['slug' => (string) $item['product_slug'], 'name' => (string) $item['product_name']],
                'color' => (string) $item['color_name'],
                'size' => (string) $item['size'],
                'image' => $item['image_path'],
                'price_paisa' => (int) $item['price_paisa'],
                'quantity' => (int) $item['quantity'],
                'line_paisa' => (int) $item['line_paisa'],
                // Pieces that can still be returned.
                'returnable' => $returnsOpen ? max(0, (int) $item['quantity'] - ($returned[(int) $item['id']] ?? 0)) : 0,
            ], $items),
            'subtotal_paisa' => (int) $order['subtotal_paisa'],
            // The discount code used, and what it took off the pieces (the total is after it).
            'discount_code' => $order['discount_code'],
            'discount_paisa' => (int) $order['discount_paisa'],
            'delivery_paisa' => (int) $order['delivery_paisa'],
            'courier' => $order['courier'],
            'tracking_no' => $order['tracking_no'],
            'packed_at' => self::time($order['packed_at']),
            'shipped_at' => self::time($order['shipped_at']),
            'delivered_at' => self::time($order['delivered_at']),
            'cancelled_at' => self::time($order['cancelled_at']),
            'cancel_reason' => $order['cancel_reason'],
            // The customer can cancel until the order is packed.
            'can_cancel' => $order['status'] === 'placed',
            'return_deadline' => self::returnDeadline($order),
            // Pieces can be returned today (delivered, and within the return window).
            'returns_open' => $returnsOpen,
            'returns' => $returns,
        ];
    }

    /**
     * An order in a list.
     *
     * @param array<string, mixed> $order
     * @return array{order_no: string, status: string, placed_at: string, item_count: int, total_paisa: int, city: string}
     */
    public static function summary(array $order): array
    {
        return [
            'order_no' => (string) $order['order_no'],
            'status' => (string) $order['status'],
            'placed_at' => (string) self::time($order['created_at']),
            'item_count' => (int) $order['item_count'],
            'total_paisa' => (int) $order['total_paisa'],
            'city' => (string) $order['city'],
        ];
    }

    private static function time(mixed $value): ?string
    {
        return $value === null ? null : gmdate(DATE_ATOM, (int) strtotime($value . ' UTC'));
    }
}
