<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Models\Settings;

/**
 * Reviews by buyers (owner decision 2026-12-02: buyers only, shown at once, staff can hide them). A buyer reviews each
 * product of a delivered order once, from the order's page, with up to 3 photos; the shop gets an email about it.
 */
final class Reviews
{
    public function __construct(
        private readonly Review $reviews,
        private readonly Order $orders,
        private readonly Product $products,
        private readonly ImageStore $images,
        private readonly Mailer $mailer,
        private readonly Settings $settings,
        private readonly Config $config,
    ) {
    }

    /**
     * Adds each item's review state to an order as its customer sees it: "open" (delivered, the product still in the
     * catalog), "done" (reviewed from this order), or null.
     *
     * @param array<string, mixed> $order the orders row
     * @param array<string, mixed> $presented Order::present()
     * @return array<string, mixed>
     */
    public function annotate(array $order, array $presented): array
    {
        $reviewed = $this->reviews->reviewedSlugs((int) $order['id']);
        $exists = [];
        foreach ($presented['items'] as $index => $item) {
            $slug = (string) $item['product']['slug'];
            $exists[$slug] ??= $this->products->findBySlug($slug) !== null;
            $presented['items'][$index]['review'] = match (true) {
                in_array($slug, $reviewed, true) => 'done',
                $order['status'] === 'delivered' && $exists[$slug] => 'open',
                default => null,
            };
        }

        return $presented;
    }

    /**
     * @param array<string, mixed> $order the orders row
     * @param array<string, mixed> $input {product: slug, rating: 1–5, title?, body}
     * @param array<string, mixed> $files photo1, photo2, photo3 (multipart uploads)
     */
    public function create(array $order, array $input, array $files): int
    {
        if ($order['status'] !== 'delivered') {
            throw new HttpException(409, 'not_delivered', 'You can review your pieces once your order is delivered.');
        }
        $data = Validator::make($input, [
            'product' => 'required|string|max:190',
            'rating' => 'required|int|min:1|max:5',
            'title' => 'nullable|string|max:120',
            'body' => 'required|string|min:10|max:2000',
        ])->validate();

        $bought = array_values(array_filter($this->orders->items((int) $order['id']), static fn (array $item): bool => $item['product_slug'] === $data['product']));
        $product = $bought === [] ? null : $this->products->findBySlug($data['product']);
        if ($product === null) {
            throw new ValidationException(['product' => 'Choose a product of this order.']);
        }
        if ($this->reviews->exists((int) $order['id'], $product['id'])) {
            throw new HttpException(409, 'already_reviewed', 'You already reviewed this product.');
        }

        $uploads = [];
        foreach (['photo1', 'photo2', 'photo3'] as $name) {
            if (is_array($files[$name] ?? null) && (int) ($files[$name]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $uploads[$name] = $files[$name];
            }
        }
        $photos = [];
        try {
            foreach ($uploads as $name => $file) {
                $stored = $this->images->storeUpload($file, 'reviews', $name);
                $photos[] = ['path' => $stored['path'], 'width' => $stored['width'], 'height' => $stored['height']];
            }
            $id = $this->reviews->create([
                'product_id' => $product['id'],
                'order_id' => (int) $order['id'],
                'customer_id' => $order['customer_id'] === null ? null : (int) $order['customer_id'],
                'author' => self::author((string) $order['name']),
                'rating' => $data['rating'],
                'title' => isset($data['title']) && trim($data['title']) !== '' ? trim($data['title']) : null,
                'body' => trim($data['body']),
                'bought' => implode(' and ', array_unique(array_map(static fn (array $item): string => "{$item['color_name']}, size {$item['size']}", $bought))),
            ], $photos);
        } catch (\Throwable $failed) {
            // Photos of a review that was not saved are not kept.
            foreach ($photos as $photo) {
                $this->images->delete($photo['path']);
            }
            throw $failed;
        }

        $this->notifyShop($product['name'], $data['rating'], (string) $order['order_no'], $data['title'] ?? null, trim($data['body']), count($photos));

        return $id;
    }

    /** "Ali Raza Khan" → "Ali K.", "Sana" → "Sana" */
    public static function author(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = $parts[0] ?? 'A customer';
        $last = count($parts) > 1 ? end($parts) : '';

        return mb_substr($first, 0, 40) . ($last !== '' ? ' ' . mb_strtoupper(mb_substr($last, 0, 1)) . '.' : '');
    }

    private function notifyShop(string $product, int $rating, string $orderNo, ?string $title, string $body, int $photos): void
    {
        $contact = $this->settings->get('contact', []);
        $shop = is_array($contact) ? (string) ($contact['email'] ?? '') : '';
        if ($shop === '') {
            return;
        }
        $stars = str_repeat('★', $rating) . str_repeat('☆', 5 - $rating);
        $web = rtrim($this->config->string('web.url'), '/');
        $this->mailer->send($shop, "New review: {$stars} {$product}", $this->mailer->render('message', [
            'heading' => "A new review of {$product}",
            'paragraphs' => array_values(array_filter([
                "{$stars} from order {$orderNo}" . ($photos > 0 ? ", with {$photos} photo" . ($photos === 1 ? '' : 's') : '') . '.',
                $title,
                $body,
                'It is on the product page already. You can hide it in the admin.',
            ])),
            'button' => 'Open the reviews',
            'link' => $web . '/admin/reviews',
            'contact' => $contact,
            'shop_url' => $web . '/',
            'preheader' => "{$stars} {$product}",
        ]));
    }
}
