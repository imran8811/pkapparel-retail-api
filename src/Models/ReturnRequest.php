<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * Returns of delivered pieces ("return" is a PHP keyword, hence the name): requested → approved (or rejected) →
 * received → refunded, by JazzCash or Easypaisa (owner decision 2026-12-02).
 */
final class ReturnRequest
{
    public const STATUSES = ['requested', 'approved', 'rejected', 'received', 'refunded'];

    public const REFUND_METHODS = ['jazzcash' => 'JazzCash', 'easypaisa' => 'Easypaisa'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $data reason, refund_method, refund_account, refund_name
     * @param array<int, int> $quantities order item id => pieces
     */
    public function create(int $orderId, array $data, array $quantities): int
    {
        $id = $this->db->insert('returns', ['order_id' => $orderId] + $data);
        foreach ($quantities as $itemId => $quantity) {
            $this->db->insert('return_items', ['return_id' => $id, 'order_item_id' => $itemId, 'quantity' => $quantity]);
        }

        return $id;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $lock = false): ?array
    {
        return $this->db->fetch('SELECT * FROM returns WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
    }

    /** @param array<string, mixed> $fields */
    public function update(int $id, array $fields): void
    {
        $this->db->update('returns', $fields, ['id' => $id]);
    }

    /** @return list<array<string, mixed>> The returns of an order, oldest first, presented with their items. */
    public function forOrder(int $orderId): array
    {
        $returns = $this->db->fetchAll('SELECT * FROM returns WHERE order_id = ? ORDER BY id', [$orderId]);

        return array_map(fn (array $return): array => self::present($return, $this->items((int) $return['id'])), $returns);
    }

    /**
     * Staff's queue: newest first, with the order's number.
     *
     * @return list<array<string, mixed>>
     */
    public function adminList(?string $status, int $limit): array
    {
        $rows = $this->db->fetchAll(
            'SELECT r.*, o.order_no, o.name, o.id AS order_id FROM returns r JOIN orders o ON o.id = r.order_id'
            . ($status === null ? '' : ' WHERE r.status = ?') . ' ORDER BY r.id DESC LIMIT ' . $limit,
            $status === null ? [] : [$status],
        );

        return array_map(fn (array $row): array => self::present($row, $this->items((int) $row['id'])) + [
            'order_id' => (int) $row['order_id'],
            'order_no' => (string) $row['order_no'],
            'customer_name' => (string) $row['name'],
        ], $rows);
    }

    /** @return array<string, int> Returns per status. */
    public function countByStatus(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS total FROM returns GROUP BY status') as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * The return's pieces with what was ordered: the variant (for the stock), and the line's value, its share of the
     * order's discount and its quantity (for the refund).
     *
     * @return list<array<string, mixed>>
     */
    public function items(int $returnId): array
    {
        return $this->db->fetchAll(
            'SELECT ri.order_item_id, ri.quantity, oi.variant_id, oi.product_name, oi.color_name, oi.size, oi.price_paisa,
                oi.line_paisa, oi.discount_paisa, oi.quantity AS ordered
             FROM return_items ri JOIN order_items oi ON oi.id = ri.order_item_id WHERE ri.return_id = ? ORDER BY ri.id',
            [$returnId],
        );
    }

    /**
     * @param array<string, mixed> $return
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    public static function present(array $return, array $items): array
    {
        // What was paid for the returned pieces: their price less their share of a discount code.
        $value = 0;
        foreach ($items as $item) {
            $value += intdiv(((int) $item['line_paisa'] - (int) $item['discount_paisa']) * (int) $item['quantity'], max(1, (int) $item['ordered']));
        }

        return [
            'id' => (int) $return['id'],
            'status' => (string) $return['status'],
            'reason' => (string) $return['reason'],
            'refund_method' => (string) $return['refund_method'],
            'refund_account' => (string) $return['refund_account'],
            'refund_name' => (string) $return['refund_name'],
            // What was paid for the returned pieces (after a discount code): the refund starts from it.
            'items_paisa' => $value,
            'refund_paisa' => $return['refund_paisa'] === null ? null : (int) $return['refund_paisa'],
            'refund_reference' => $return['refund_reference'],
            'staff_note' => $return['staff_note'],
            'created_at' => gmdate(DATE_ATOM, (int) strtotime($return['created_at'] . ' UTC')),
            'refunded_at' => $return['refunded_at'] === null ? null : gmdate(DATE_ATOM, (int) strtotime($return['refunded_at'] . ' UTC')),
            'items' => array_map(static fn (array $item): array => [
                'order_item_id' => (int) $item['order_item_id'],
                'product_name' => (string) $item['product_name'],
                'color' => (string) $item['color_name'],
                'size' => (string) $item['size'],
                'quantity' => (int) $item['quantity'],
            ], $items),
        ];
    }
}
