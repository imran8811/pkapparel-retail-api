<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * Discount codes staff create (Admin → Discount codes). Their uses are counted from the orders that were not cancelled,
 * so a cancelled order gives its use back.
 */
final class DiscountCode
{
    /** percent: value 1–90 (% off) · amount: value in paisa · free_delivery: no value. */
    public const KINDS = ['percent', 'amount', 'free_delivery'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->db->fetch('SELECT * FROM discount_codes WHERE id = ?', [$id]);

        return $row === null ? null : self::decode($row);
    }

    /**
     * The code as customers type it (any case, spaces around ignored).
     *
     * @return array<string, mixed>|null
     */
    public function findByCode(string $code, bool $lock = false): ?array
    {
        $row = $this->db->fetch('SELECT * FROM discount_codes WHERE code = ?' . ($lock ? ' FOR UPDATE' : ''), [self::normalise($code)]);

        return $row === null ? null : self::decode($row);
    }

    public function codeTaken(string $code, ?int $exceptId = null): bool
    {
        return $this->db->fetchValue('SELECT id FROM discount_codes WHERE code = ? AND id <> ?', [self::normalise($code), $exceptId ?? 0]) !== null;
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): int
    {
        return $this->db->insert('discount_codes', $data);
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        $this->db->update('discount_codes', $data, ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM discount_codes WHERE id = ?', [$id]);
    }

    /** Orders that used the code and were not cancelled; with an email address, only that customer's. */
    public function uses(int $id, ?string $email = null): int
    {
        return (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM orders WHERE discount_code_id = ? AND status <> 'cancelled'" . ($email === null ? '' : ' AND email = ?'),
            $email === null ? [$id] : [$id, Customer::normaliseEmail($email)],
        );
    }

    /** Orders that ever used the code (cancelled ones too): a code with orders is kept for their history. */
    public function hasOrders(int $id): bool
    {
        return $this->db->fetchValue('SELECT id FROM orders WHERE discount_code_id = ? LIMIT 1', [$id]) !== null;
    }

    /**
     * Every code, newest first, with its uses and the discounts given.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT d.*,
                (SELECT COUNT(*) FROM orders o WHERE o.discount_code_id = d.id AND o.status <> 'cancelled') AS uses,
                (SELECT COALESCE(SUM(o.discount_paisa), 0) FROM orders o WHERE o.discount_code_id = d.id AND o.status <> 'cancelled') AS discounted_paisa
             FROM discount_codes d ORDER BY d.id DESC",
        );

        return array_map(static fn (array $row): array => self::decode($row) + [
            'uses' => (int) $row['uses'],
            'discounted_paisa' => (int) $row['discounted_paisa'],
        ], $rows);
    }

    /** " eid20 " → "EID20" */
    public static function normalise(string $code): string
    {
        return strtoupper(trim($code));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'code' => (string) $row['code'],
            'kind' => (string) $row['kind'],
            'value' => (int) $row['value'],
            'min_subtotal_paisa' => $row['min_subtotal_paisa'] === null ? null : (int) $row['min_subtotal_paisa'],
            'starts_on' => $row['starts_on'],
            'ends_on' => $row['ends_on'],
            'max_uses' => $row['max_uses'] === null ? null : (int) $row['max_uses'],
            'once_per_customer' => (int) $row['once_per_customer'] === 1,
            'applies_to_sale' => (int) $row['applies_to_sale'] === 1,
            'is_active' => (int) $row['is_active'] === 1,
            'note' => $row['note'],
            'created_at' => gmdate(DATE_ATOM, (int) strtotime($row['created_at'] . ' UTC')),
        ];
    }
}
