<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * Newsletters written in the admin: draft → sending (a delivery per subscriber, sent in hourly batches by the cron job)
 * → sent.
 */
final class Newsletter
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): int
    {
        return $this->db->insert('newsletters', $data);
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        $this->db->update('newsletters', $data, ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM newsletters WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id, bool $lock = false): ?array
    {
        return $this->db->fetch('SELECT * FROM newsletters WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
    }

    /**
     * Every newsletter, newest first, with how far its sending got.
     *
     * @return list<array<string, mixed>>
     */
    public function all(int $limit = 100): array
    {
        $rows = $this->db->fetchAll(
            "SELECT n.*, s.name AS staff,
                (SELECT COUNT(*) FROM newsletter_deliveries d WHERE d.newsletter_id = n.id) AS recipients,
                (SELECT COUNT(*) FROM newsletter_deliveries d WHERE d.newsletter_id = n.id AND d.status = 'sent') AS sent,
                (SELECT COUNT(*) FROM newsletter_deliveries d WHERE d.newsletter_id = n.id AND d.status = 'failed') AS failed
             FROM newsletters n LEFT JOIN staff_users s ON s.id = n.staff_id ORDER BY n.id DESC LIMIT " . $limit,
        );

        return array_map(static fn (array $row): array => self::present($row) + [
            'staff' => $row['staff'],
            'recipients' => (int) $row['recipients'],
            'sent' => (int) $row['sent'],
            'failed' => (int) $row['failed'],
        ], $rows);
    }

    /** Creates a pending delivery for every subscribed address; returns how many. */
    public function queue(int $id): int
    {
        return $this->db->execute(
            "INSERT IGNORE INTO newsletter_deliveries (newsletter_id, subscriber_id)
             SELECT ?, id FROM newsletter_subscribers WHERE status = 'subscribed' ORDER BY id",
            [$id],
        );
    }

    /**
     * The next deliveries to send, oldest first, with the subscriber and the newsletter.
     *
     * @return list<array<string, mixed>>
     */
    public function pendingDeliveries(int $limit): array
    {
        return $this->db->fetchAll(
            "SELECT d.id, d.newsletter_id, s.email, s.token, s.status AS subscriber_status
             FROM newsletter_deliveries d JOIN newsletter_subscribers s ON s.id = d.subscriber_id
             JOIN newsletters n ON n.id = d.newsletter_id
             WHERE d.status = 'pending' AND n.status = 'sending' ORDER BY d.id LIMIT " . $limit,
        );
    }

    public function markDelivery(int $deliveryId, string $status): void
    {
        $this->db->execute(
            'UPDATE newsletter_deliveries SET status = ?, sent_at = ' . ($status === 'skipped' ? 'NULL' : 'UTC_TIMESTAMP()') . ' WHERE id = ?',
            [$status, $deliveryId],
        );
    }

    /** Newsletters whose every delivery is done become "sent". */
    public function finishDone(): void
    {
        $this->db->execute(
            "UPDATE newsletters n SET n.status = 'sent', n.finished_at = UTC_TIMESTAMP()
             WHERE n.status = 'sending' AND NOT EXISTS (SELECT 1 FROM newsletter_deliveries d WHERE d.newsletter_id = n.id AND d.status = 'pending')",
        );
    }

    /** Emails sent in the last hour (newsletters and back-in-stock alerts share the hourly budget). */
    public function sentInLastHour(): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM newsletter_deliveries WHERE sent_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR")
            + (int) $this->db->fetchValue("SELECT COUNT(*) FROM stock_alerts WHERE sent_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR");
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function present(array $row): array
    {
        $time = static fn (mixed $value): ?string => $value === null ? null : gmdate(DATE_ATOM, (int) strtotime($value . ' UTC'));

        return [
            'id' => (int) $row['id'],
            'subject' => (string) $row['subject'],
            'body' => (string) $row['body'],
            'button_label' => $row['button_label'],
            'button_url' => $row['button_url'],
            'status' => (string) $row['status'],
            'queued_at' => $time($row['queued_at']),
            'finished_at' => $time($row['finished_at']),
            'created_at' => $time($row['created_at']),
            'updated_at' => $time($row['updated_at']),
        ];
    }
}
