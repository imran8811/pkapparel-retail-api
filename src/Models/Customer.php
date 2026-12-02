<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/** Customer accounts: email and password (owner decision 2026-12-02). Staff accounts are separate (StaffUser). */
final class Customer
{
    public const STATUSES = ['active', 'blocked'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM customers WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        return $this->db->fetch('SELECT * FROM customers WHERE email = ?', [self::normaliseEmail($email)]);
    }

    public function emailTaken(string $email, ?int $exceptId = null): bool
    {
        return $this->db->fetchValue('SELECT id FROM customers WHERE email = ? AND id <> ?', [self::normaliseEmail($email), $exceptId ?? 0]) !== null;
    }

    public function create(string $email, string $password, string $name): int
    {
        return $this->db->insert('customers', [
            'email' => self::normaliseEmail($email),
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'name' => $name,
        ]);
    }

    public function updateName(int $id, string $name): void
    {
        $this->db->update('customers', ['name' => $name], ['id' => $id]);
    }

    /** A new email address must be confirmed again. */
    public function changeEmail(int $id, string $email): void
    {
        $this->db->update('customers', ['email' => self::normaliseEmail($email), 'email_verified_at' => null], ['id' => $id]);
    }

    public function updatePassword(int $id, string $password): void
    {
        $this->db->update('customers', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], ['id' => $id]);
    }

    public function markVerified(int $id): void
    {
        $this->db->execute('UPDATE customers SET email_verified_at = UTC_TIMESTAMP() WHERE id = ? AND email_verified_at IS NULL', [$id]);
    }

    public function recordLogin(int $id): void
    {
        $this->db->execute('UPDATE customers SET last_login_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
    }

    public function setStatus(int $id, string $status): void
    {
        $this->db->update('customers', ['status' => $status], ['id' => $id]);
    }

    /**
     * Staff's list, newest first, with each account's orders (not cancelled) and their value.
     *
     * @return list<array<string, mixed>>
     */
    public function adminList(?string $search, int $limit): array
    {
        $where = '';
        $params = [];
        if ($search !== null && $search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where = 'WHERE c.email LIKE ? OR c.name LIKE ?';
            $params = [$like, $like];
        }
        $rows = $this->db->fetchAll(
            "SELECT c.*,
                (SELECT COUNT(*) FROM orders o WHERE o.customer_id = c.id AND o.status <> 'cancelled') AS orders,
                (SELECT COALESCE(SUM(o.total_paisa), 0) FROM orders o WHERE o.customer_id = c.id AND o.status <> 'cancelled') AS total_paisa
             FROM customers c {$where} ORDER BY c.id DESC LIMIT " . $limit,
            $params,
        );

        return array_map(static fn (array $row): array => self::present($row) + [
            'status' => (string) $row['status'],
            'orders' => (int) $row['orders'],
            'total_paisa' => (int) $row['total_paisa'],
            'last_login_at' => $row['last_login_at'] === null ? null : gmdate(DATE_ATOM, (int) strtotime($row['last_login_at'] . ' UTC')),
        ], $rows);
    }

    public static function normaliseEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * What the customer sees about their own account (never the password hash).
     *
     * @param array<string, mixed> $row
     * @return array{id: int, email: string, email_verified: bool, name: string, created_at: string}
     */
    public static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'email_verified' => $row['email_verified_at'] !== null,
            'name' => (string) $row['name'],
            'created_at' => gmdate(DATE_ATOM, (int) strtotime($row['created_at'] . ' UTC')),
        ];
    }
}
