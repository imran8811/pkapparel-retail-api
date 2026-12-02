<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\Settings;

/**
 * Daily clean-ups (bin/cron.php runs them once a day): guest carts nobody touched for 30 days, expired logins and email
 * links, old rate-limit counters, newsletter sign-ups never confirmed, and old back-in-stock requests. It records when
 * it ran.
 */
final class DailyJob
{
    public const GUEST_CART_DAYS = 30;

    public function __construct(private readonly Database $db, private readonly TokenService $tokens, private readonly Settings $settings)
    {
    }

    /** @return array<string, int> What was removed. */
    public function run(): array
    {
        $done = [
            'guest carts' => $this->db->execute('DELETE FROM carts WHERE customer_id IS NULL AND updated_at < UTC_TIMESTAMP() - INTERVAL ' . self::GUEST_CART_DAYS . ' DAY'),
            'expired logins' => $this->tokens->purgeExpired(),
            'old email links' => $this->db->execute('DELETE FROM customer_tokens WHERE expires_at < UTC_TIMESTAMP() - INTERVAL 30 DAY'),
            'old rate limits' => $this->db->execute('DELETE FROM rate_limits WHERE window_start < UTC_TIMESTAMP() - INTERVAL 1 DAY'),
            'unconfirmed sign-ups' => $this->db->execute("DELETE FROM newsletter_subscribers WHERE status = 'pending' AND created_at < UTC_TIMESTAMP() - INTERVAL 30 DAY
                AND NOT EXISTS (SELECT 1 FROM newsletter_deliveries d WHERE d.subscriber_id = newsletter_subscribers.id)"),
            'old stock alerts' => $this->db->execute("DELETE FROM stock_alerts WHERE (status = 'sent' AND sent_at < UTC_TIMESTAMP() - INTERVAL 90 DAY)
                OR (status = 'waiting' AND created_at < UTC_TIMESTAMP() - INTERVAL 365 DAY)"),
        ];
        $this->settings->set('daily_job', ['last_run_at' => gmdate(DATE_ATOM)]);

        return $done;
    }

    /** @return array<string, int>|null what was removed, or null when it already ran today (Pakistan date) */
    public function runIfDue(): ?array
    {
        $last = $this->settings->get('daily_job', []);
        $lastRun = is_array($last) && is_string($last['last_run_at'] ?? null) ? strtotime($last['last_run_at']) : false;
        $zone = new \DateTimeZone('Asia/Karachi');
        $today = (new \DateTimeImmutable('now', $zone))->format('Y-m-d');
        if ($lastRun !== false && (new \DateTimeImmutable('@' . $lastRun))->setTimezone($zone)->format('Y-m-d') === $today) {
            return null;
        }

        return $this->run();
    }
}
