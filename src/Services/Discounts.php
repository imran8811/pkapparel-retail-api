<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Money;
use App\Models\DiscountCode;
use App\Models\Settings;

/**
 * Discount codes, sale prices and free delivery: what an order's pieces cost (owner decisions 2026-12-02, question 22).
 *
 * - A code takes a percentage or an amount off the pieces it applies to, or makes delivery free. Unless staff allow it,
 *   it does not apply to pieces already on sale.
 * - Free delivery above an amount (Admin → Company & delivery) counts the pieces after the code's discount.
 */
final class Discounts
{
    public function __construct(private readonly DiscountCode $codes, private readonly Settings $settings)
    {
    }

    /** The delivery charge of an order, in paisa (Rs 150 to start). */
    public function deliveryFee(): int
    {
        return max(0, (int) ($this->deliverySettings()['fee_paisa'] ?? 0));
    }

    /** The amount from which delivery is free, or null when there is none. */
    public function freeDeliveryOver(): ?int
    {
        $over = $this->deliverySettings()['free_over_paisa'] ?? null;

        return is_numeric($over) && (int) $over > 0 ? (int) $over : null;
    }

    /**
     * What a code does to an order's pieces. With an email address, a once-per-customer code also checks that customer's
     * earlier orders (guests give theirs at checkout).
     *
     * @param list<array{line_paisa: int, on_sale: bool}> $lines the lines that can be ordered
     * @return array{code: array<string, mixed>, discount_paisa: int, free_delivery: bool}
     * @throws DiscountRejected with the reason for the customer
     */
    public function apply(string $typed, array $lines, ?string $email, bool $lock = false): array
    {
        $code = $this->codes->findByCode($typed, $lock);
        if ($code === null || !$code['is_active']) {
            throw new DiscountRejected('This code is not valid.');
        }
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Karachi')))->format('Y-m-d');
        if ($code['starts_on'] !== null && $today < $code['starts_on']) {
            throw new DiscountRejected('This code can be used from ' . self::day((string) $code['starts_on']) . '.');
        }
        if ($code['ends_on'] !== null && $today > $code['ends_on']) {
            throw new DiscountRejected('This code has expired.');
        }

        $eligible = 0;
        $onSale = 0;
        foreach ($lines as $line) {
            if ($line['on_sale'] && !$code['applies_to_sale']) {
                $onSale += $line['line_paisa'];
            } else {
                $eligible += $line['line_paisa'];
            }
        }
        if ($eligible === 0) {
            throw new DiscountRejected($onSale > 0 ? 'This code does not apply to items on sale.' : 'Add something to your cart first.');
        }
        if ($code['min_subtotal_paisa'] !== null && $eligible < $code['min_subtotal_paisa']) {
            throw new DiscountRejected(sprintf(
                'This code needs %s of %s. Add %s more.',
                Money::format($code['min_subtotal_paisa']),
                $code['applies_to_sale'] ? 'items' : 'items not on sale',
                Money::format($code['min_subtotal_paisa'] - $eligible),
            ));
        }
        if ($code['max_uses'] !== null && $this->codes->uses($code['id']) >= $code['max_uses']) {
            throw new DiscountRejected('This code has been used up.');
        }
        if ($code['once_per_customer'] && $email !== null && $this->codes->uses($code['id'], $email) > 0) {
            throw new DiscountRejected('You have already used this code.');
        }

        // Whole rupees: the cash collected on delivery has no paisa.
        $discount = match ($code['kind']) {
            'percent' => intdiv(intdiv($eligible * $code['value'], 100), 100) * 100,
            'amount' => min($code['value'], $eligible),
            default => 0,
        };

        return ['code' => $code, 'discount_paisa' => $discount, 'free_delivery' => $code['kind'] === 'free_delivery'];
    }

    /**
     * Shares an order's discount among the lines it applies to, in proportion to their value, in whole rupees (the rest
     * of the rounding goes to the last one), so returned pieces are refunded at what was paid for them.
     *
     * @param list<array{line_paisa: int, on_sale: bool}> $lines
     * @return list<int> each line's share, in the lines' order
     */
    public static function shares(array $lines, int $discount, bool $appliesToSale): array
    {
        $shares = array_fill(0, count($lines), 0);
        $eligible = [];
        $total = 0;
        foreach ($lines as $index => $line) {
            if (!$line['on_sale'] || $appliesToSale) {
                $eligible[] = $index;
                $total += $line['line_paisa'];
            }
        }
        if ($discount <= 0 || $total <= 0) {
            return $shares;
        }
        $given = 0;
        foreach ($eligible as $position => $index) {
            $share = $position === count($eligible) - 1 ? $discount - $given : intdiv(intdiv($lines[$index]['line_paisa'] * $discount, $total), 100) * 100;
            $shares[$index] = $share;
            $given += $share;
        }

        return $shares;
    }

    /**
     * The delivery charge after a code and free delivery above an amount (counted after the discount).
     */
    public function delivery(int $subtotal, int $discount, bool $freeByCode): int
    {
        if ($subtotal <= 0 || $freeByCode) {
            return 0;
        }
        $over = $this->freeDeliveryOver();

        return $over !== null && $subtotal - $discount >= $over ? 0 : $this->deliveryFee();
    }

    /** @return array<string, mixed> */
    private function deliverySettings(): array
    {
        $delivery = $this->settings->get('delivery', []);

        return is_array($delivery) ? $delivery : [];
    }

    /** "2026-12-25" → "25 December 2026" */
    private static function day(string $date): string
    {
        return (new \DateTimeImmutable($date))->format('j F Y');
    }
}
