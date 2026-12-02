<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Newsletter;

/**
 * Sends the emails that do not go out at once, from the cron job (bin/cron.php, every 15 minutes): back-in-stock
 * alerts first, then newsletter batches. Together they stay within the hourly budget staff set (Admin → Newsletter),
 * spread over the hour, because the hosting's own hourly limit also counts the order emails.
 */
final class MailQueue
{
    /** Each run uses at most this share of the hourly budget (the cron job runs about four times an hour). */
    private const RUNS_PER_HOUR = 4;

    public function __construct(
        private readonly Newsletter $newsletters,
        private readonly NewsletterService $newsletter,
        private readonly StockAlerts $alerts,
    ) {
    }

    /** @return array{alerts: int, newsletters: int, failed: int} what was sent */
    public function run(): array
    {
        $perHour = $this->newsletter->perHour();
        $budget = max(0, min($perHour - $this->newsletters->sentInLastHour(), (int) ceil($perHour / self::RUNS_PER_HOUR)));

        $alerts = $this->alerts->sendReady($budget);
        $budget -= $alerts;

        $sent = 0;
        $failed = 0;
        if ($budget > 0) {
            foreach ($this->newsletters->pendingDeliveries($budget) as $delivery) {
                if ($delivery['subscriber_status'] !== 'subscribed') {
                    // Unsubscribed after the newsletter was queued.
                    $this->newsletters->markDelivery((int) $delivery['id'], 'skipped');
                    continue;
                }
                if ($this->newsletter->deliver($delivery)) {
                    $this->newsletters->markDelivery((int) $delivery['id'], 'sent');
                    $sent++;
                } else {
                    $this->newsletters->markDelivery((int) $delivery['id'], 'failed');
                    $failed++;
                }
            }
        }
        $this->newsletters->finishDone();

        return ['alerts' => $alerts, 'newsletters' => $sent, 'failed' => $failed];
    }
}
