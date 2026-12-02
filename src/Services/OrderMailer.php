<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Money;
use App\Models\Order;
use App\Models\ReturnRequest;
use App\Models\Settings;

/**
 * Order emails (owner decision 2026-12-02: customers hear from the shop by email only). Customers' emails link to
 * the order's page (with its key, so guests can open it too); the shop's notices go to its contact email and link to
 * the order in the admin.
 */
final class OrderMailer
{
    public function __construct(
        private readonly Mailer $mailer,
        private readonly Order $orders,
        private readonly ReturnRequest $returns,
        private readonly Config $config,
        private readonly Settings $settings,
    ) {
    }

    /** A new order: its summary to the customer, a notice to the shop. */
    public function placed(int $orderId): void
    {
        [$row, $order] = $this->load($orderId) ?? [null, null];
        if ($row === null) {
            return;
        }
        $this->mailer->send(
            $order['email'],
            "Your order {$order['order_no']} | PK Apparel",
            $this->mailer->render('order-placed', $this->data($order) + [
                'link' => $this->orderLink($row),
                'preheader' => 'Thank you! Pay ' . Money::format($order['total_paisa']) . ' in cash when your order arrives.',
            ]),
            $this->shopEmail(),
        );
        $this->toShop($row, $order, "New order {$order['order_no']}: " . Money::format($order['total_paisa']) . ", {$order['address']['city']}", 'order-placed-staff');
    }

    public function shipped(int $orderId): void
    {
        $this->toCustomer($orderId, 'Your order is on its way', static fn (array $order): array => [
            sprintf('We handed your order to %s%s.', $order['courier'], $order['tracking_no'] ? ", tracking number {$order['tracking_no']}" : ''),
            'Please keep ' . Money::format($order['total_paisa']) . ' ready to pay in cash when it arrives.',
        ]);
    }

    public function delivered(int $orderId): void
    {
        $this->toCustomer($orderId, 'Your order was delivered', static fn (array $order): array => [
            'Thank you for shopping with PK Apparel. We hope you like your order.',
            sprintf('Something not right? You can return pieces until %s (%d days after delivery) from your order\'s page.', self::day((string) $order['return_deadline']), Order::RETURN_DAYS),
        ]);
    }

    public function cancelled(int $orderId, bool $byCustomer): void
    {
        $this->toCustomer($orderId, 'Your order is cancelled', static fn (array $order): array => array_values(array_filter([
            $byCustomer ? 'As you asked, we cancelled your order. Nothing is due.' : 'We are sorry: we had to cancel your order. Nothing is due.',
            $order['cancel_reason'] && !$byCustomer ? "Reason: {$order['cancel_reason']}" : null,
        ])), true);
        if ($byCustomer) {
            [$row, $order] = $this->load($orderId) ?? [null, null];
            if ($row !== null) {
                $this->toShop($row, $order, "Order {$order['order_no']} cancelled by the customer", 'order-update', [
                    'heading' => 'Cancelled by the customer',
                    'paragraphs' => ['The customer cancelled this order before it was packed. Its pieces are back in stock.'],
                    'button' => 'Open the order',
                ]);
            }
        }
    }

    /** A customer asked to return pieces: a notice to the shop, and what happens next to the customer. */
    public function returnRequested(int $orderId, int $returnId): void
    {
        [$row, $order] = $this->load($orderId) ?? [null, null];
        $return = $this->returnOf($order, $returnId);
        if ($row === null || $return === null) {
            return;
        }
        $this->toCustomer($orderId, 'We received your return request', static fn (): array => [
            sprintf('You asked to return %s.', self::pieces($return)),
            'We will check your request and email you how to send the pieces back.',
        ]);
        $this->toShop($row, $order, "Return request for {$order['order_no']}", 'order-update', [
            'heading' => 'A customer asked to return pieces',
            'paragraphs' => [
                'Pieces: ' . self::pieces($return) . '.',
                "Reason: {$return['reason']}",
                sprintf('Refund to %s %s (%s).', ReturnRequest::REFUND_METHODS[$return['refund_method']] ?? $return['refund_method'], $return['refund_account'], $return['refund_name']),
            ],
            'button' => 'Open the order',
        ]);
    }

    /** A return was approved, rejected or refunded. */
    public function returnUpdated(int $orderId, int $returnId): void
    {
        [, $order] = $this->load($orderId) ?? [null, null];
        $return = $this->returnOf($order, $returnId);
        if ($return === null) {
            return;
        }
        $method = ReturnRequest::REFUND_METHODS[$return['refund_method']] ?? $return['refund_method'];
        [$heading, $paragraphs] = match ($return['status']) {
            'approved' => ['Your return is approved', array_values(array_filter([
                sprintf('You can send back %s.', self::pieces($return)),
                $return['staff_note'],
                sprintf('Once they arrive, we refund you by %s to %s.', $method, $return['refund_account']),
            ]))],
            'rejected' => ['About your return request', array_values(array_filter([
                'We are sorry: we cannot accept this return.',
                $return['staff_note'],
            ]))],
            'refunded' => ['Your refund is on its way', array_values(array_filter([
                sprintf('We sent %s by %s to %s.', Money::format((int) $return['refund_paisa']), $method, $return['refund_account']),
                $return['refund_reference'] ? "Transaction ID: {$return['refund_reference']}" : null,
            ]))],
            default => [null, []],
        };
        if ($heading !== null) {
            $this->toCustomer($orderId, $heading, static fn (): array => $paragraphs);
        }
    }

    /** @param callable(array<string, mixed>): list<string> $paragraphs */
    private function toCustomer(int $orderId, string $heading, callable $paragraphs, bool $summary = false): void
    {
        [$row, $order] = $this->load($orderId) ?? [null, null];
        if ($row === null) {
            return;
        }
        $this->mailer->send(
            $order['email'],
            "{$heading} ({$order['order_no']}) | PK Apparel",
            $this->mailer->render('order-update', $this->data($order) + [
                'heading' => $heading,
                'paragraphs' => $paragraphs($order),
                'summary' => $summary,
                'link' => $this->orderLink($row),
                'button' => 'View your order',
                'preheader' => $heading,
            ]),
            $this->shopEmail(),
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $order
     * @param array<string, mixed> $extra
     */
    private function toShop(array $row, array $order, string $subject, string $template, array $extra = []): void
    {
        $shop = $this->shopEmail();
        if ($shop === null) {
            return;
        }
        $this->mailer->send($shop, $subject, $this->mailer->render($template, $this->data($order) + $extra + [
            'summary' => true,
            'link' => $this->webUrl('/admin/orders/' . $row['id']),
            'preheader' => $subject,
        ]), $order['email']);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>}|null The order's row and its presented form. */
    private function load(int $orderId): ?array
    {
        $row = $this->orders->find($orderId);

        return $row === null ? null : [$row, Order::present($row, $this->orders->items($orderId), $this->returns->forOrder($orderId))];
    }

    /**
     * @param array<string, mixed>|null $order
     * @return array<string, mixed>|null
     */
    private function returnOf(?array $order, int $returnId): ?array
    {
        foreach ($order['returns'] ?? [] as $return) {
            if ($return['id'] === $returnId) {
                return $return;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $return "2 × Slim jeans (Black, 32) and 1 × Hoodie (Grey, M)" */
    private static function pieces(array $return): string
    {
        return implode(' and ', array_map(
            static fn (array $item): string => "{$item['quantity']} × {$item['product_name']} ({$item['color']}, {$item['size']})",
            $return['items'],
        ));
    }

    /** "2026-12-09" → "9 December 2026" */
    private static function day(string $date): string
    {
        return (new \DateTimeImmutable($date))->format('j F Y');
    }

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function data(array $order): array
    {
        return ['order' => $order, 'contact' => $this->settings->get('contact', []), 'shop_url' => $this->webUrl('/')];
    }

    private function shopEmail(): ?string
    {
        $contact = $this->settings->get('contact', []);
        $email = is_array($contact) ? (string) ($contact['email'] ?? '') : '';

        return $email === '' ? null : $email;
    }

    /** @param array<string, mixed> $row */
    private function orderLink(array $row): string
    {
        return $this->webUrl('/orders/' . $row['order_no'] . '?key=' . $row['access_key']);
    }

    private function webUrl(string $path): string
    {
        return rtrim($this->config->string('web.url'), '/') . $path;
    }
}
