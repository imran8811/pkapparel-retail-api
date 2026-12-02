<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\DiscountCode;
use App\Models\Product;
use App\Models\ProductColor;

/**
 * The cart of a customer or a guest. It is always priced from the catalog (the sale price while a product is on sale),
 * and checks the stock: a size can only be added up to the pieces in stock. Lines whose product, colour or stock changed
 * after they were added are marked, and checkout waits until they are fixed. A discount code typed in the cart is kept
 * with it and checked each time the cart is shown.
 */
final class CartService
{
    public function __construct(
        private readonly Cart $carts,
        private readonly Product $products,
        private readonly ProductColor $colors,
        private readonly Database $db,
        private readonly Discounts $discounts,
        private readonly Customer $customers,
    ) {
    }

    /**
     * The cart as the shop shows it.
     *
     * @return array<string, mixed>
     */
    public function view(?int $customerId, ?string $guestToken): array
    {
        return $this->presentCart($this->find($customerId, $guestToken), $customerId);
    }

    /**
     * Keeps a discount code with the cart, once it applies to it.
     *
     * @return array<string, mixed>
     * @throws ValidationException (field "code") with the reason it does not apply
     */
    public function applyCode(?int $customerId, ?string $guestToken, string $code): array
    {
        $cartId = $this->find($customerId, $guestToken);
        $lines = $cartId === null ? [] : $this->carts->lines($cartId);
        if ($cartId === null || $lines === []) {
            throw new ValidationException(['code' => 'Add something to your cart first.']);
        }
        try {
            $this->discounts->apply($code, self::orderable($lines), $this->emailOf($customerId));
        } catch (DiscountRejected $rejected) {
            throw new ValidationException(['code' => $rejected->getMessage()]);
        }
        $this->carts->setDiscountCode($cartId, DiscountCode::normalise($code));

        return $this->presentCart($cartId, $customerId);
    }

    /** @return array<string, mixed> */
    public function removeCode(?int $customerId, ?string $guestToken): array
    {
        $cartId = $this->find($customerId, $guestToken);
        if ($cartId !== null) {
            $this->carts->setDiscountCode($cartId, null);
        }

        return $this->presentCart($cartId, $customerId);
    }

    /**
     * Adds pieces of one colour and size of a product the shop shows.
     *
     * @return array{cart: array<string, mixed>, token: ?string} token: a new guest cart's token, for its cookie
     */
    public function add(?int $customerId, ?string $guestToken, string $productSlug, string $colorSlug, string $size, int $quantity): array
    {
        $product = $this->products->findVisibleBySlug($productSlug) ?? throw HttpException::notFound('This product is not in the shop any more.');
        $color = null;
        foreach ($this->colors->forProducts([$product['id']], true, 1)[$product['id']] ?? [] as $shown) {
            if ($shown['slug'] === $colorSlug) {
                $color = $shown;
            }
        }
        if ($color === null) {
            throw new ValidationException(['color' => 'Choose one of the colours shown.']);
        }
        $variant = $this->db->fetch('SELECT id, stock FROM variants WHERE color_id = ? AND size = ?', [$color['id'], $size]);
        if ($variant === null || !in_array($size, $product['sizes'], true)) {
            throw new ValidationException(['size' => 'Choose one of the sizes shown.']);
        }

        $newToken = null;
        $cartId = $this->find($customerId, $guestToken);
        if ($cartId === null) {
            if ($customerId !== null) {
                $cartId = $this->carts->createForCustomer($customerId);
            } else {
                ['id' => $cartId, 'token' => $newToken] = $this->carts->createGuest();
            }
        }

        $wanted = $this->carts->quantityOf($cartId, (int) $variant['id']) + $quantity;
        self::checkStock((int) $variant['stock'], $wanted, $wanted - $quantity);
        $this->carts->setQuantity($cartId, (int) $variant['id'], $wanted);

        return ['cart' => $this->presentCart($cartId, $customerId), 'token' => $newToken];
    }

    /** Sets a line's quantity (at most the pieces in stock). */
    /** @return array<string, mixed> */
    public function update(?int $customerId, ?string $guestToken, int $lineId, int $quantity): array
    {
        $cartId = $this->find($customerId, $guestToken);
        $line = $cartId === null ? null : $this->carts->findLine($cartId, $lineId);
        if ($cartId === null || $line === null) {
            throw HttpException::notFound('This item is not in your cart.');
        }
        $stock = (int) $this->db->fetchValue('SELECT stock FROM variants WHERE id = ?', [$line['variant_id']]);
        self::checkStock($stock, $quantity, 0);
        $this->carts->setQuantity($cartId, $line['variant_id'], $quantity);

        return $this->presentCart($cartId, $customerId);
    }

    /** @return array<string, mixed> */
    public function remove(?int $customerId, ?string $guestToken, int $lineId): array
    {
        $cartId = $this->find($customerId, $guestToken);
        if ($cartId === null || $this->carts->findLine($cartId, $lineId) === null) {
            throw HttpException::notFound('This item is not in your cart.');
        }
        $this->carts->removeLine($cartId, $lineId);

        return $this->presentCart($cartId, $customerId);
    }

    /**
     * At login or signup, a guest's cart joins the account's: the same colour and size add up (to at most the stock),
     * and the guest cart is removed.
     */
    public function mergeGuest(string $guestToken, int $customerId): void
    {
        $guestId = $this->carts->idForToken($guestToken);
        if ($guestId === null) {
            return;
        }
        $this->db->transaction(function () use ($guestId, $customerId): void {
            $cartId = $this->carts->idForCustomer($customerId) ?? $this->carts->createForCustomer($customerId);
            // A code typed as a guest comes along, unless the account's cart has one.
            $code = $this->carts->discountCode($guestId);
            if ($code !== null && $this->carts->discountCode($cartId) === null) {
                $this->carts->setDiscountCode($cartId, $code);
            }
            foreach ($this->carts->lines($guestId) as $line) {
                $quantity = $this->carts->quantityOf($cartId, (int) $line['variant_id']) + (int) $line['quantity'];
                $this->carts->setQuantity($cartId, (int) $line['variant_id'], max(1, min($quantity, (int) $line['stock'])));
            }
            $this->carts->delete($guestId);
        });
    }

    /** The cart of a customer or a guest, if they have one. */
    public function find(?int $customerId, ?string $guestToken): ?int
    {
        if ($customerId !== null) {
            return $this->carts->idForCustomer($customerId);
        }

        return $guestToken === null ? null : $this->carts->idForToken($guestToken);
    }

    /** A line can hold at most the pieces in stock. */
    private static function checkStock(int $stock, int $wanted, int $already): void
    {
        if ($stock <= 0) {
            throw new ValidationException(['size' => 'This size is sold out.']);
        }
        if ($wanted > $stock) {
            throw new ValidationException(['quantity' => $already > 0
                ? sprintf('Only %d left in this size, and %d %s already in your cart.', $stock, $already, $already === 1 ? 'is' : 'are')
                : sprintf('Only %d left in this size.', $stock)]);
        }
    }

    /**
     * A line's state:
     * - ok: can be ordered;
     * - reduced: fewer pieces are left than the line holds;
     * - sold_out: none left in this size;
     * - unavailable: the product or colour is no longer in the shop, or the size no longer sold.
     *
     * @param array<string, mixed> $line a row of Cart::lines(), with `stock` as it is now
     */
    public static function lineState(array $line): string
    {
        $sizes = json_decode((string) $line['product_sizes'], true) ?: [];

        return match (true) {
            $line['product_status'] !== 'active' || (int) $line['color_active'] !== 1 || $line['image_path'] === null || !in_array($line['size'], $sizes, true) => 'unavailable',
            (int) $line['stock'] <= 0 => 'sold_out',
            (int) $line['quantity'] > (int) $line['stock'] => 'reduced',
            default => 'ok',
        };
    }

    /**
     * The lines that can be ordered as they are, with their value and whether they are on sale (for discount codes).
     *
     * @param list<array<string, mixed>> $lines rows of Cart::lines()
     * @return list<array{line_paisa: int, on_sale: bool}>
     */
    public static function orderable(array $lines): array
    {
        $orderable = [];
        foreach ($lines as $line) {
            if (self::lineState($line) === 'ok') {
                $orderable[] = ['line_paisa' => (int) $line['price_paisa'] * (int) $line['quantity'], 'on_sale' => (int) $line['on_sale'] === 1];
            }
        }

        return $orderable;
    }

    /** @return array<string, mixed> */
    private function presentCart(?int $cartId, ?int $customerId): array
    {
        if ($cartId === null) {
            return $this->present([], null, null);
        }

        return $this->present($this->carts->lines($cartId), $this->carts->discountCode($cartId), $this->emailOf($customerId));
    }

    private function emailOf(?int $customerId): ?string
    {
        $customer = $customerId === null ? null : $this->customers->find($customerId);

        return $customer === null ? null : (string) $customer['email'];
    }

    /**
     * Each line with its state (lineState), and the totals: the subtotal counts the lines that can be ordered as they
     * are; the discount code takes its share off them (or shows why it does not apply); delivery is charged once
     * there is something to order, unless the code or free delivery above an amount (after the discount) waives it.
     * Checkout waits until every line can be ordered and the code applies.
     *
     * @param list<array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    private function present(array $lines, ?string $code, ?string $email): array
    {
        $items = [];
        $count = 0;
        $subtotal = 0;
        $ready = true;
        foreach ($lines as $line) {
            $quantity = (int) $line['quantity'];
            $state = self::lineState($line);
            $price = (int) $line['price_paisa'];
            $items[] = [
                'id' => (int) $line['id'],
                'product' => ['slug' => (string) $line['product_slug'], 'name' => (string) $line['product_name']],
                'color' => ['slug' => (string) $line['color_slug'], 'name' => (string) $line['color_name']],
                'size' => (string) $line['size'],
                'image' => $line['image_path'] === null ? null : ['path' => (string) $line['image_path'], 'alt' => (string) $line['image_alt']],
                'price_paisa' => $price,
                // The regular price, while the product is on sale.
                'was_paisa' => (int) $line['on_sale'] === 1 ? (int) $line['regular_price_paisa'] : null,
                'quantity' => $quantity,
                'line_paisa' => $price * $quantity,
                'state' => $state,
                'available' => $state === 'reduced' ? (int) $line['stock'] : null,
            ];
            $count += $quantity;
            if ($state === 'ok') {
                $subtotal += $price * $quantity;
            } else {
                $ready = false;
            }
        }

        $discount = null;
        $discountPaisa = 0;
        $freeByCode = false;
        if ($code !== null && $items !== []) {
            try {
                $applied = $this->discounts->apply($code, self::orderable($lines), $email);
                $discountPaisa = $applied['discount_paisa'];
                $freeByCode = $applied['free_delivery'];
                $discount = ['code' => $applied['code']['code'], 'paisa' => $discountPaisa, 'free_delivery' => $freeByCode, 'error' => null];
            } catch (DiscountRejected $rejected) {
                $discount = ['code' => DiscountCode::normalise($code), 'paisa' => 0, 'free_delivery' => false, 'error' => $rejected->getMessage()];
                $ready = false;
            }
        }
        $delivery = $this->discounts->delivery($subtotal, $discountPaisa, $freeByCode);
        $over = $this->discounts->freeDeliveryOver();

        return [
            'items' => $items,
            'item_count' => $count,
            'subtotal_paisa' => $subtotal,
            'discount' => $discount,
            'discount_paisa' => $discountPaisa,
            'delivery_paisa' => $delivery,
            'total_paisa' => $subtotal - $discountPaisa + $delivery,
            // Free delivery from this amount (after the discount), and how much more the cart needs for it.
            'free_delivery_over_paisa' => $over,
            'free_delivery_missing_paisa' => $over !== null && $delivery > 0 ? $over - ($subtotal - $discountPaisa) : null,
            'can_checkout' => $ready && $items !== [],
        ];
    }
}
