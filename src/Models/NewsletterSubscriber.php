<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/** Newsletter subscribers: pending until they open the confirmation link, then subscribed, or unsubscribed. */
final class NewsletterSubscriber
{
    public const STATUSES = ['pending', 'subscribed', 'unsubscribed'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        return $this->db->fetch('SELECT * FROM newsletter_subscribers WHERE email = ?', [Customer::normaliseEmail($email)]);
    }

    /** @return array<string, mixed>|null */
    public function findByToken(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return null;
        }
        $row = $this->db->fetch('SELECT * FROM newsletter_subscribers WHERE token = ?', [$token]);

        return $row !== null && hash_equals((string) $row['token'], $token) ? $row : null;
    }

    /** @return array<string, mixed> A new pending subscriber. */
    public function create(string $email): array
    {
        $id = $this->db->insert('newsletter_subscribers', ['email' => Customer::normaliseEmail($email), 'token' => bin2hex(random_bytes(16))]);

        return (array) $this->db->fetch('SELECT * FROM newsletter_subscribers WHERE id = ?', [$id]);
    }

    /** @param array<string, mixed> $fields */
    public function update(int $id, array $fields): void
    {
        $this->db->update('newsletter_subscribers', $fields, ['id' => $id]);
    }

    /** @return array<string, int> Subscribers per status. */
    public function countByStatus(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS total FROM newsletter_subscribers GROUP BY status') as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }
}
