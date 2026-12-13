<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\ValidationException;

/**
 * Changes to a colour's stock, size by size, each kept in stock_movements with who made it and why:
 * - received: pieces added (e.g. from the factory);
 * - counted: the pieces actually there after counting (the difference is recorded);
 * - damaged: pieces taken out (damaged or lost).
 * Orders take pieces out with the reason "sold" (App\Services\OrderService) and put them back as "cancelled",
 * "undelivered" or "returned" (putBack).
 */
final class Stock
{
    public const REASONS = ['received', 'counted', 'damaged'];

    /** Pieces of one size and colour. */
    public const MAX_PIECES = 100000;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Applies one change to a colour's sizes in a single transaction. The variants are locked while it runs, so two
     * changes (or, later, an order) cannot overwrite each other.
     *
     * @param array<string, int> $quantities size => pieces: received or damaged pieces, or the counted stock
     * @return int how many sizes changed
     * @throws ValidationException when a size is unknown, more pieces would be taken out than are in stock, or nothing changes
     */
    public function update(int $colorId, string $reason, array $quantities, ?string $note, ?int $staffId): int
    {
        return $this->db->transaction(function () use ($colorId, $reason, $quantities, $note, $staffId): int {
            $changed = $this->apply($colorId, $reason, $quantities, $note, $staffId);
            if ($changed === 0) {
                throw new ValidationException(['quantities' => $reason === 'counted'
                    ? 'These counts are the same as the stock: nothing to change.'
                    : 'Enter the pieces of at least one size.']);
            }

            return $changed;
        });
    }

    /**
     * Like update(), but a change that changes nothing (e.g. counts equal to the stock) is no error: used when a
     * product is saved with the stock of all its colours (App\Services\ProductVariations).
     *
     * @param array<string, int> $quantities size => pieces
     * @return int how many sizes changed
     * @throws ValidationException when a size is unknown or more pieces would be taken out than are in stock
     */
    public function apply(int $colorId, string $reason, array $quantities, ?string $note, ?int $staffId): int
    {
        return $this->db->transaction(function () use ($colorId, $reason, $quantities, $note, $staffId): int {
            $variants = [];
            foreach ($this->db->fetchAll('SELECT id, size, stock FROM variants WHERE color_id = ? FOR UPDATE', [$colorId]) as $row) {
                $variants[(string) $row['size']] = ['id' => (int) $row['id'], 'stock' => (int) $row['stock']];
            }

            // Every size is checked before anything is written, so all problems are reported together.
            $changes = [];
            $errors = [];
            foreach ($quantities as $size => $pieces) {
                $size = (string) $size;
                $variant = $variants[$size] ?? null;
                if ($variant === null) {
                    $errors["quantities.{$size}"] = "This product has no size {$size}.";
                    continue;
                }
                $change = match ($reason) {
                    'received' => $pieces,
                    'damaged' => -$pieces,
                    'counted' => $pieces - $variant['stock'],
                };
                if ($variant['stock'] + $change < 0) {
                    $errors["quantities.{$size}"] = sprintf('Only %d in stock.', $variant['stock']);
                } elseif ($change !== 0) {
                    $changes[] = [$variant, $change];
                }
            }
            if ($errors !== []) {
                throw new ValidationException($errors);
            }

            foreach ($changes as [$variant, $change]) {
                $after = $variant['stock'] + $change;
                $this->db->execute('UPDATE variants SET stock = ? WHERE id = ?', [$after, $variant['id']]);
                $this->db->insert('stock_movements', [
                    'variant_id' => $variant['id'],
                    'change_qty' => $change,
                    'stock_after' => $after,
                    'reason' => $reason,
                    'note' => $note,
                    'staff_id' => $staffId,
                ]);
            }

            return count($changes);
        });
    }

    /**
     * Puts pieces of an order back in stock (cancelled, undelivered or returned), with a movement pointing to the
     * order. Nothing happens for a variant that no longer exists (its colour or size was removed).
     */
    public function putBack(?int $variantId, int $pieces, string $reason, int $orderId, ?int $staffId): void
    {
        if ($variantId === null || $pieces <= 0) {
            return;
        }
        $this->db->transaction(function () use ($variantId, $pieces, $reason, $orderId, $staffId): void {
            $stock = $this->db->fetchValue('SELECT stock FROM variants WHERE id = ? FOR UPDATE', [$variantId]);
            if ($stock === null) {
                return;
            }
            $after = (int) $stock + $pieces;
            $this->db->execute('UPDATE variants SET stock = ? WHERE id = ?', [$after, $variantId]);
            $this->db->insert('stock_movements', [
                'variant_id' => $variantId,
                'change_qty' => $pieces,
                'stock_after' => $after,
                'reason' => $reason,
                'staff_id' => $staffId,
                'order_id' => $orderId,
            ]);
        });
    }

    /**
     * The latest changes to a product's stock, newest first.
     *
     * @return list<array{id: int, color: string, size: string, change: int, stock_after: int, reason: string, note: ?string, staff: ?string, order_no: ?string, created_at: string}>
     */
    public function history(int $productId, int $limit = 50): array
    {
        $rows = $this->db->fetchAll(
            'SELECT m.id, c.name AS color, v.size, m.change_qty, m.stock_after, m.reason, m.note, s.name AS staff, o.order_no, m.created_at
             FROM stock_movements m
             JOIN variants v ON v.id = m.variant_id
             JOIN product_colors c ON c.id = v.color_id
             LEFT JOIN staff_users s ON s.id = m.staff_id
             LEFT JOIN orders o ON o.id = m.order_id
             WHERE v.product_id = ?
             ORDER BY m.id DESC
             LIMIT ' . $limit,
            [$productId],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'color' => (string) $row['color'],
            'size' => (string) $row['size'],
            'change' => (int) $row['change_qty'],
            'stock_after' => (int) $row['stock_after'],
            'reason' => (string) $row['reason'],
            'note' => $row['note'],
            'staff' => $row['staff'],
            'order_no' => $row['order_no'],
            'created_at' => gmdate(DATE_ATOM, (int) strtotime($row['created_at'] . ' UTC')),
        ], $rows);
    }
}
