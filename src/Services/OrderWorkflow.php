<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Models\Order;

/**
 * The steps of an order: placed → packed → shipped (courier and tracking number) → delivered, or back undelivered,
 * or cancelled (by staff until it is shipped, by the customer until it is packed). Each step is recorded in the
 * order's history; cancelled and undelivered orders put their pieces back in stock. The customer is emailed when
 * the order ships, is delivered or is cancelled.
 */
final class OrderWorkflow
{
    /** The statuses each step starts from. */
    private const FROM = [
        'packed' => ['placed'],
        'shipped' => ['placed', 'packed'],
        'delivered' => ['shipped'],
        'undelivered' => ['shipped'],
        'cancelled' => ['placed', 'packed'],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly Order $orders,
        private readonly Stock $stock,
        private readonly OrderMailer $mailer,
    ) {
    }

    /**
     * @param array{courier?: ?string, tracking_no?: ?string, reason?: ?string} $details
     * @throws HttpException 409 when the order is not at a step this one follows
     */
    public function move(int $orderId, string $step, array $details, ?int $staffId, bool $byCustomer = false): void
    {
        $this->db->transaction(function () use ($orderId, $step, $details, $staffId, $byCustomer): void {
            $order = $this->orders->find($orderId, true) ?? throw HttpException::notFound('This order does not exist.');
            $allowed = $byCustomer ? ['placed'] : (self::FROM[$step] ?? []);
            if (!in_array($order['status'], $allowed, true)) {
                throw new HttpException(409, 'wrong_step', $byCustomer
                    ? 'This order is already being prepared, so it can no longer be cancelled here. Please contact us.'
                    : sprintf('This order is %s: it cannot be marked as %s.', $order['status'], $step));
            }

            $now = gmdate('Y-m-d H:i:s');
            $fields = ['status' => $step];
            $note = null;
            switch ($step) {
                case 'packed':
                    $fields['packed_at'] = $now;
                    break;
                case 'shipped':
                    $courier = trim((string) ($details['courier'] ?? ''));
                    if ($courier === '') {
                        throw new ValidationException(['courier' => 'Enter the courier.']);
                    }
                    $fields += ['shipped_at' => $now, 'courier' => $courier, 'tracking_no' => ($details['tracking_no'] ?? null) ?: null];
                    $note = $courier . ($fields['tracking_no'] ? ", tracking number {$fields['tracking_no']}" : '');
                    break;
                case 'delivered':
                    $fields['delivered_at'] = $now;
                    break;
                case 'cancelled':
                    $fields += ['cancelled_at' => $now, 'cancel_reason' => ($details['reason'] ?? null) ?: null];
                    $note = $fields['cancel_reason'];
                    break;
                case 'undelivered':
                    $note = ($details['reason'] ?? null) ?: null;
                    break;
            }
            $this->orders->update($orderId, $fields);
            $this->orders->addEvent($orderId, $step, $note, $staffId, $byCustomer);

            if ($step === 'cancelled' || $step === 'undelivered') {
                foreach ($this->orders->items($orderId) as $item) {
                    $this->stock->putBack($item['variant_id'] === null ? null : (int) $item['variant_id'], (int) $item['quantity'], $step, $orderId, $staffId);
                }
            }
        });

        match ($step) {
            'shipped' => $this->mailer->shipped($orderId),
            'delivered' => $this->mailer->delivered($orderId),
            'cancelled' => $this->mailer->cancelled($orderId, $byCustomer),
            default => null,
        };
    }

    /** A note in the order's history, for staff only. */
    public function note(int $orderId, string $note, int $staffId): void
    {
        $this->orders->find($orderId) ?? throw HttpException::notFound('This order does not exist.');
        $this->orders->addEvent($orderId, 'note', $note, $staffId);
    }
}
