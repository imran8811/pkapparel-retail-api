<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Money;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Order;
use App\Models\ReturnRequest;

/**
 * Returns (owner decision 2026-12-02: within 7 days of delivery, refunded by JazzCash or Easypaisa):
 * the customer asks to return pieces → staff approve (with how to send them back) or reject (with why) → the pieces
 * arrive and go back in stock → staff send the refund and record its amount and transaction ID. Each step is in the
 * order's history and emailed to the customer.
 */
final class Returns
{
    public function __construct(
        private readonly Database $db,
        private readonly Order $orders,
        private readonly ReturnRequest $returns,
        private readonly Stock $stock,
        private readonly OrderMailer $mailer,
    ) {
    }

    /**
     * @param array<string, mixed> $input {items: [{id, quantity}], reason, refund_method, refund_account, refund_name}
     */
    public function request(int $orderId, array $input): int
    {
        $data = Validator::make($input, [
            'reason' => 'required|string|min:3|max:500',
            'refund_method' => 'required|in:' . implode(',', array_keys(ReturnRequest::REFUND_METHODS)),
            'refund_account' => 'required|phone',
            'refund_name' => 'required|string|min:2|max:120',
        ])->validate();
        // JazzCash and Easypaisa accounts are Pakistani mobile numbers: 03XX-XXXXXXX, or +92 3XX XXXXXXX.
        if (preg_match('/^(?:92|0)?3\d{9}$/', (string) preg_replace('/\D/', '', $data['refund_account'])) !== 1) {
            throw new ValidationException(['refund_account' => 'Enter the mobile number of the account, e.g. 0300-1234567.']);
        }
        $wanted = [];
        foreach (is_array($input['items'] ?? null) ? $input['items'] : [] as $item) {
            $quantity = is_array($item) ? (int) ($item['quantity'] ?? 0) : 0;
            if ($quantity > 0) {
                $wanted[(int) $item['id']] = ($wanted[(int) $item['id']] ?? 0) + $quantity;
            }
        }
        if ($wanted === []) {
            throw new ValidationException(['items' => 'Choose the pieces you want to return.']);
        }

        $returnId = $this->db->transaction(function () use ($orderId, $data, $wanted): int {
            $order = $this->orders->find($orderId, true) ?? throw HttpException::notFound('This order does not exist.');
            if (!Order::returnsOpen($order)) {
                throw new HttpException(409, 'returns_closed', $order['status'] === 'delivered'
                    ? sprintf('Returns are possible for %d days after delivery, and that time has passed. Please contact us.', Order::RETURN_DAYS)
                    : 'Pieces can be returned once the order is delivered.');
            }
            $presented = Order::present($order, $this->orders->items($orderId), $this->returns->forOrder($orderId));
            $returnable = array_column($presented['items'], 'returnable', 'id');
            foreach ($wanted as $itemId => $quantity) {
                if ($quantity > ($returnable[$itemId] ?? 0)) {
                    throw new ValidationException(['items' => 'You can return at most the pieces you received and have not returned yet.']);
                }
            }
            $id = $this->returns->create($orderId, $data, $wanted);
            $this->orders->addEvent($orderId, 'return_requested', $data['reason'], null, true);

            return $id;
        });
        $this->mailer->returnRequested($orderId, $returnId);

        return $returnId;
    }

    /**
     * approve {note?} · reject {note} · receive · refund {refund_paisa, reference}
     *
     * @param array<string, mixed> $input
     */
    public function update(int $returnId, string $action, array $input, int $staffId): void
    {
        $data = Validator::make($input, [
            'note' => 'nullable|string|max:500',
            'refund_paisa' => 'nullable|int|min:0|max:100000000',
            'reference' => 'nullable|string|max:80',
        ])->validate();

        $orderId = $this->db->transaction(function () use ($returnId, $action, $data, $staffId): int {
            $return = $this->returns->find($returnId, true) ?? throw HttpException::notFound('This return does not exist.');
            $orderId = (int) $return['order_id'];
            [$from, $to, $event] = match ($action) {
                'approve' => ['requested', 'approved', 'return_approved'],
                'reject' => ['requested', 'rejected', 'return_rejected'],
                'receive' => ['approved', 'received', 'return_received'],
                'refund' => ['received', 'refunded', 'refunded'],
                default => throw HttpException::notFound('Unknown step.'),
            };
            if ($return['status'] !== $from) {
                throw new HttpException(409, 'wrong_step', "This return is {$return['status']}: it cannot be {$to} now.");
            }

            $fields = ['status' => $to];
            $note = $data['note'] ?? null;
            if ($action === 'approve' || $action === 'reject') {
                if ($action === 'reject' && $note === null) {
                    throw new ValidationException(['note' => 'Tell the customer why.']);
                }
                $fields['staff_note'] = $note;
            }
            if ($action === 'refund') {
                if (!isset($data['refund_paisa'])) {
                    throw new ValidationException(['refund_paisa' => 'Enter the amount you sent.']);
                }
                $fields += ['refund_paisa' => $data['refund_paisa'], 'refund_reference' => $data['reference'] ?? null, 'refunded_at' => gmdate('Y-m-d H:i:s')];
                $note = Money::format($data['refund_paisa']) . (isset($data['reference']) ? ", transaction ID {$data['reference']}" : '');
            }
            $this->returns->update($returnId, $fields);
            $this->orders->addEvent($orderId, $event, $note, $staffId);

            if ($action === 'receive') {
                foreach ($this->returns->items($returnId) as $item) {
                    $this->stock->putBack($item['variant_id'] === null ? null : (int) $item['variant_id'], (int) $item['quantity'], 'returned', $orderId, $staffId);
                }
            }

            return $orderId;
        });

        if ($action !== 'receive') {
            $this->mailer->returnUpdated($orderId, $returnId);
        }
    }
}
