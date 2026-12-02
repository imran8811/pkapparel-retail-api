<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\Money;
use App\Core\ValidationException;
use App\Models\Product;
use App\Models\ProductColor;
use App\Models\Settings;
use App\Models\StockAlert;
use App\Core\Database;

/**
 * Back-in-stock alerts (owner decision 2026-12-02, question 22): anyone can leave an email address for a sold-out size
 * of a colour, and gets one email when it is in stock again (sent by the cron job, within the hourly email budget).
 */
final class StockAlerts
{
    public function __construct(
        private readonly StockAlert $alerts,
        private readonly Product $products,
        private readonly ProductColor $colors,
        private readonly Database $db,
        private readonly Mailer $mailer,
        private readonly Settings $settings,
        private readonly Config $config,
    ) {
    }

    /** @throws HttpException 409 when the size is in stock (it can be ordered now) */
    public function request(string $productSlug, string $colorSlug, string $size, string $email, ?int $customerId): void
    {
        $product = $this->products->findVisibleBySlug($productSlug) ?? throw HttpException::notFound('This product is not in the shop any more.');
        $color = null;
        foreach ($this->colors->forProducts([$product['id']], true, 1)[$product['id']] ?? [] as $shown) {
            if ($shown['slug'] === $colorSlug) {
                $color = $shown;
            }
        }
        $variant = $color === null || !in_array($size, $product['sizes'], true) ? null
            : $this->db->fetch('SELECT id, stock FROM variants WHERE color_id = ? AND size = ?', [$color['id'], $size]);
        if ($variant === null) {
            throw new ValidationException(['size' => 'Choose one of the sizes shown.']);
        }
        if ((int) $variant['stock'] > 0) {
            throw new HttpException(409, 'in_stock', 'Good news: this size is in stock. You can order it now.');
        }
        $this->alerts->request((int) $variant['id'], $email, $customerId);
    }

    /**
     * Emails the requests whose size is back in stock.
     *
     * @return int how many were sent
     */
    public function sendReady(int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }
        $web = rtrim($this->config->string('web.url'), '/');
        $sent = 0;
        foreach ($this->alerts->ready($limit) as $alert) {
            $link = $web . '/products/' . $alert['product_slug'] . '?color=' . rawurlencode((string) $alert['color_slug']);
            $html = $this->mailer->render('message', [
                'heading' => "{$alert['product_name']} is back in stock",
                'image' => $alert['image_path'] === null ? null : ['url' => $web . '/' . $alert['image_path'], 'alt' => "{$alert['product_name']} in {$alert['color_name']}"],
                'paragraphs' => [
                    sprintf('Good news: %s in %s, size %s, is back in stock (%s).', $alert['product_name'], $alert['color_name'], $alert['size'], Money::format((int) $alert['price_paisa'])),
                    'Popular sizes sell out quickly, so order soon if you want it.',
                ],
                'button' => 'Shop it now',
                'link' => $link,
                'contact' => $this->settings->get('contact', []),
                'shop_url' => $web . '/',
                'preheader' => "Size {$alert['size']} in {$alert['color_name']} is back.",
            ]);
            if ($this->mailer->send((string) $alert['email'], "Back in stock: {$alert['product_name']} | PK Apparel", $html)) {
                $this->alerts->markSent((int) $alert['id']);
                $sent++;
            }
        }

        return $sent;
    }
}
