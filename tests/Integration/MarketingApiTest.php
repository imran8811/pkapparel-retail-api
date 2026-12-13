<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Models\Settings;
use App\Models\StaffUser;
use App\Services\Discounts;
use App\Services\MailQueue;
use App\Services\Stock;

/**
 * Marketing through App::handle (owner decisions 2026-12-02): sale prices, discount codes, free delivery above an
 * amount, reviews with photos, wishlists, back-in-stock alerts, the newsletter and banners.
 */
final class MarketingApiTest extends IntegrationTestCase
{
    private const TEST_IP = '192.0.2.84';

    private const GUEST = 'mkt-guest@example.test';

    private const STAFF = 'mkt-staff@example.test';

    private const PASSWORD = 'gilgit summer 2026';

    private const ADDRESS = ['name' => 'Ali Raza', 'phone' => '0333-1234567', 'line1' => 'House 7, Street 3', 'city' => 'Multan'];

    private const SUBSCRIBER = 'mkt-reader@example.test';

    private string $staff = '';

    /** @var array<string, mixed> */
    private array $savedSettings = [];

    /** @var array<string, int> "color/size" => variant id */
    private array $variants = [];

    /** @var list<string> uploaded files to delete */
    private array $uploads = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $settings = $this->app->container->get(Settings::class);
        $this->savedSettings = ['contact' => $settings->get('contact'), 'delivery' => $settings->get('delivery'), 'newsletter' => $settings->get('newsletter')];
        $settings->set('contact', ['phone' => '0300-1111111', 'whatsapp' => null, 'email' => 'mkt-shop@example.test']);
        $settings->set('delivery', ['fee_paisa' => 15000, 'free_over_paisa' => null]);
        $this->makeProducts();
        $this->app->container->get(StaffUser::class)->create('Marketing Staff', self::STAFF, self::PASSWORD);
        $this->staff = $this->send('POST', '/v1/admin/auth/login', ['email' => self::STAFF, 'password' => self::PASSWORD])->decoded()['data']['token'];
    }

    protected function tearDown(): void
    {
        $settings = $this->app->container->get(Settings::class);
        foreach ($this->savedSettings as $group => $value) {
            if ($value === null) {
                $this->db->execute('DELETE FROM settings WHERE name = ?', [$group]);
            } else {
                $settings->set($group, $value);
            }
        }
        foreach ($this->db->fetchAll("SELECT ri.path FROM review_images ri JOIN reviews r ON r.id = ri.review_id JOIN products p ON p.id = r.product_id WHERE p.slug LIKE 'zz-mkt-%'") as $row) {
            $this->uploads[] = (string) $row['path'];
        }
        $this->cleanUp();
        foreach ($this->uploads as $path) {
            @unlink(dirname(__DIR__, 2) . '/public/' . $path);
        }
    }

    public function testSalePricesDiscountCodesAndFreeDelivery(): void
    {
        $tee = $this->send('GET', '/v1/products/zz-mkt-tee')->decoded()['data'];
        self::assertSame([100000, 150000], [$tee['price_paisa'], $tee['was_paisa']], 'On sale: the sale price, and the regular one');
        $product = (int) $this->db->fetchValue("SELECT id FROM products WHERE slug = 'zz-mkt-tee'");
        $edit = $this->send('GET', "/v1/admin/products/{$product}", null, $this->staff)->decoded()['data'];
        // This product's rows were made without photo files: only the price is sent, not its colours.
        unset($edit['colors']);
        $edit['sale_price_paisa'] = 150000;
        self::assertSame(['sale_price_paisa' => 'The sale price must be below the price.'], $this->send('PUT', "/v1/admin/products/{$product}", $edit, $this->staff)->decoded()['error']['fields']);

        $this->code(['code' => 'zzten', 'kind' => 'percent', 'value' => 10, 'min_subtotal_paisa' => 200000, 'once_per_customer' => true]);
        $this->code(['code' => 'ZZONE', 'kind' => 'amount', 'value' => 50000, 'max_uses' => 1]);
        $this->code(['code' => 'ZZOLD', 'kind' => 'percent', 'value' => 5, 'ends_on' => gmdate('Y-m-d', time() - 3 * 86400)]);
        self::assertSame(['code' => 'Another code is called this already.'], $this->send('POST', '/v1/admin/discount-codes', ['code' => 'ZZTEN', 'kind' => 'free_delivery'], $this->staff)->decoded()['error']['fields']);
        self::assertSame(['value' => 'Enter a percentage from 1 to 90.'], $this->send('POST', '/v1/admin/discount-codes', ['code' => 'ZZBIG', 'kind' => 'percent', 'value' => 95], $this->staff)->decoded()['error']['fields']);

        // Codes do not apply to pieces on sale, unless staff allow it.
        $cart = $this->add('zz-mkt-tee', 'white', 'M');
        self::assertSame(['code' => 'This code does not apply to items on sale.'], $this->applyCode($cart, 'ZZTEN')->decoded()['error']['fields']);
        $this->add('zz-mkt-jeans', 'black', '32', $cart);
        self::assertSame('This code has expired.', $this->applyCode($cart, 'ZZOLD')->decoded()['error']['fields']['code']);

        // 10% of the jeans (not of the sale tee); free delivery from Rs 3,500, counted after the discount.
        $this->app->container->get(Settings::class)->set('delivery', ['fee_paisa' => 15000, 'free_over_paisa' => 350000]);
        $view = $this->applyCode($cart, ' zzten ')->decoded()['data'];
        self::assertSame(['ZZTEN', 30000, null], [$view['discount']['code'], $view['discount_paisa'], $view['discount']['error']]);
        self::assertSame([400000, 0, 370000], [$view['subtotal_paisa'], $view['delivery_paisa'], $view['total_paisa']]);
        self::assertSame([100000, 150000], [$view['items'][0]['price_paisa'], $view['items'][0]['was_paisa']]);
        $this->app->container->get(Settings::class)->set('delivery', ['fee_paisa' => 15000, 'free_over_paisa' => 380000]);
        $view = $this->send('GET', '/v1/cart', null, null, $cart)->decoded()['data'];
        self::assertSame([15000, 10000], [$view['delivery_paisa'], $view['free_delivery_missing_paisa']], 'Rs 3,700 after the discount: Rs 100 short of free delivery');

        [$id, $orderNo, $key] = $this->checkout($cart);
        $order = $this->db->fetch('SELECT discount_code, discount_paisa, delivery_paisa, total_paisa FROM orders WHERE id = ?', [$id]);
        self::assertSame(['ZZTEN', 30000, 15000, 385000], [$order['discount_code'], (int) $order['discount_paisa'], (int) $order['delivery_paisa'], (int) $order['total_paisa']]);
        self::assertSame([0, 30000], array_map('intval', array_column($this->db->fetchAll('SELECT discount_paisa FROM order_items WHERE order_id = ? ORDER BY id', [$id]), 'discount_paisa')), 'The discount is the jeans\' share');
        $mail = $this->mailLog();
        self::assertStringContainsString("Discount (ZZTEN)\n -Rs 300\n\n Delivery\n Rs 150\n\n Total, cash on delivery\n Rs 3,850", $mail);

        // Once per customer: the same email address cannot use it again (guests are checked at checkout).
        $second = $this->add('zz-mkt-jeans', 'black', '32');
        self::assertSame(200, $this->applyCode($second, 'ZZTEN')->status());
        $refused = $this->send('POST', '/v1/checkout', self::ADDRESS + ['email' => self::GUEST], null, $second);
        self::assertSame([409, 'discount_invalid'], [$refused->status(), $refused->decoded()['error']['code']]);
        self::assertStringContainsString('You have already used this code.', $refused->decoded()['error']['message']);

        // A code used up comes back when its order is cancelled.
        $this->send('DELETE', '/v1/cart/discount', null, null, $second);
        $this->applyCode($second, 'ZZONE');
        [$oneId, $oneNo, $oneKey] = $this->checkout($second);
        $third = $this->add('zz-mkt-jeans', 'black', '32');
        self::assertSame('This code has been used up.', $this->applyCode($third, 'ZZONE')->decoded()['error']['fields']['code']);
        $this->send('POST', "/v1/orders/{$oneNo}/cancel", ['key' => $oneKey]);
        self::assertSame(200, $this->applyCode($third, 'ZZONE')->status());

        // A refund starts from what was paid: the jeans less their share of the discount.
        $this->step($id, 'shipped', ['courier' => 'TCS']);
        $this->step($id, 'delivered');
        $jeans = $this->send('GET', "/v1/orders/{$orderNo}", ['key' => $key])->decoded()['data']['items'][1];
        $returned = $this->send('POST', "/v1/orders/{$orderNo}/returns", [
            'key' => $key, 'items' => [['id' => $jeans['id'], 'quantity' => 1]], 'reason' => 'Too big',
            'refund_method' => 'easypaisa', 'refund_account' => '0345-1234567', 'refund_name' => 'Ali Raza',
        ])->decoded()['data'];
        self::assertSame(270000, $returned['returns'][0]['items_paisa']);

        $codes = array_column($this->send('GET', '/v1/admin/discount-codes', null, $this->staff)->decoded()['data'], null, 'code');
        self::assertSame([1, 30000], [$codes['ZZTEN']['uses'], $codes['ZZTEN']['discounted_paisa']]);
        self::assertSame(409, $this->send('DELETE', "/v1/admin/discount-codes/{$codes['ZZTEN']['id']}", null, $this->staff)->status(), 'Kept for its orders');
        self::assertSame(204, $this->send('DELETE', "/v1/admin/discount-codes/{$codes['ZZOLD']['id']}", null, $this->staff)->status());
        self::assertGreaterThanOrEqual(30000, $this->send('GET', '/v1/admin/reports', ['days' => 7], $this->staff)->decoded()['data']['summary']['discount_paisa']);

        // Whole rupees: no paisa in the cash collected, nor in a line's share of the discount.
        self::assertSame([29900, 15000], Discounts::shares([['line_paisa' => 299900, 'on_sale' => false], ['line_paisa' => 150000, 'on_sale' => false]], 44900, false));
        $this->code(['code' => 'ZZSEVEN', 'kind' => 'percent', 'value' => 7]);
        $odd = $this->add('zz-mkt-tee', 'white', 'M');
        $this->db->execute("UPDATE products SET sale_price_paisa = 99900 WHERE slug = 'zz-mkt-tee'");
        $this->db->execute("UPDATE discount_codes SET applies_to_sale = 1 WHERE code = 'ZZSEVEN'");
        self::assertSame(6900, $this->applyCode($odd, 'ZZSEVEN')->decoded()['data']['discount_paisa'], '7% of Rs 999 is Rs 69.93: Rs 69 off');
    }

    public function testReviewsWishlistsAndBackInStockAlerts(): void
    {
        [$id, $orderNo, $key] = $this->checkout($this->add('zz-mkt-jeans', 'black', '32'));
        $review = fn (array $fields, array $files = []): Response => $this->multipart("/v1/orders/{$orderNo}/reviews", $fields + ['key' => $key], $files);
        $fields = ['product' => 'zz-mkt-jeans', 'rating' => '5', 'title' => 'Perfect fit', 'body' => 'Soft denim and the size is exactly right.'];
        self::assertSame('not_delivered', $review($fields)->decoded()['error']['code']);

        $this->step($id, 'shipped', ['courier' => 'TCS']);
        $this->step($id, 'delivered');
        self::assertSame('open', $this->send('GET', "/v1/orders/{$orderNo}", ['key' => $key])->decoded()['data']['items'][0]['review']);
        self::assertSame(['body' => 'Must be at least 10 characters.'], $review(['body' => 'Nice'] + $fields)->decoded()['error']['fields'] ?? null);
        $photo = $this->photo();
        $done = $review($fields, ['photo1' => ['tmp_name' => $photo, 'name' => 'my jeans.jpg', 'error' => UPLOAD_ERR_OK, 'size' => filesize($photo)]]);
        @unlink($photo);
        self::assertSame(200, $done->status(), $done->body());
        self::assertSame('done', $done->decoded()['data']['items'][0]['review']);
        self::assertSame('already_reviewed', $review($fields)->decoded()['error']['code']);

        $page = $this->send('GET', '/v1/products/zz-mkt-jeans')->decoded()['data'];
        self::assertSame(['average' => 5.0, 'count' => 1], $page['rating']);
        self::assertSame(['Ali R.', 'Perfect fit', 'Black, size 32', 1], [$page['reviews'][0]['author'], $page['reviews'][0]['title'], $page['reviews'][0]['bought'], count($page['reviews'][0]['photos'])]);
        self::assertStringStartsWith('uploads/reviews/', $page['reviews'][0]['photos'][0]['path']);
        self::assertStringContainsString('Subject: New review: ★★★★★ Zz mkt jeans', $this->mailLog());

        $listed = $this->send('GET', '/v1/admin/reviews', null, $this->staff)->decoded()['data'][0];
        self::assertSame([$orderNo, 'visible'], [$listed['order_no'], $listed['status']]);
        self::assertSame(204, $this->send('PUT', "/v1/admin/reviews/{$listed['id']}", ['status' => 'hidden'], $this->staff)->status());
        $page = $this->send('GET', '/v1/products/zz-mkt-jeans')->decoded()['data'];
        self::assertSame([null, []], [$page['rating'], $page['reviews']], 'A hidden review is not shown');

        // Wishlists, for accounts.
        $token = $this->send('POST', '/v1/account/signup', ['name' => 'Mkt Customer', 'email' => 'mkt-customer@example.test', 'password' => self::PASSWORD])->decoded()['data']['token'];
        self::assertSame(['zz-mkt-jeans'], $this->send('PUT', '/v1/account/wishlist/zz-mkt-jeans', null, $token)->decoded()['data']['slugs']);
        $this->send('PUT', '/v1/account/wishlist/zz-mkt-tee', null, $token);
        $wishlist = $this->send('GET', '/v1/account/wishlist', null, $token)->decoded()['data'];
        self::assertSame(['zz-mkt-tee', 'zz-mkt-jeans'], array_column($wishlist['items'], 'slug'), 'The latest first');
        self::assertSame(['zz-mkt-tee'], $this->send('DELETE', '/v1/account/wishlist/zz-mkt-jeans', null, $token)->decoded()['data']['slugs']);
        self::assertSame(404, $this->send('PUT', '/v1/account/wishlist/zz-no-such-product', null, $token)->status());
        self::assertSame(401, $this->send('GET', '/v1/account/wishlist')->status(), 'Accounts only');

        // Back in stock: one email when the size is in stock again.
        $alert = ['product' => 'zz-mkt-jeans', 'color' => 'black', 'size' => '30', 'email' => 'Mkt-Waiting@example.test'];
        self::assertSame(201, $this->send('POST', '/v1/stock-alerts', $alert)->status());
        self::assertSame(201, $this->send('POST', '/v1/stock-alerts', $alert)->status(), 'Asking twice is fine');
        self::assertSame('in_stock', $this->send('POST', '/v1/stock-alerts', ['size' => '32'] + $alert)->decoded()['error']['code']);
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM stock_alerts WHERE email = 'mkt-waiting@example.test'"));
        self::assertContains('Zz mkt jeans', array_column($this->send('GET', '/v1/admin/reports', null, $this->staff)->decoded()['data']['waiting'], 'product_name'));

        $this->app->container->get(Settings::class)->set('newsletter', ['per_hour' => 1000]);
        $color = (int) $this->db->fetchValue('SELECT color_id FROM variants WHERE id = ?', [$this->variants['black/30']]);
        $this->app->container->get(Stock::class)->update($color, 'received', ['30' => 3], null, null);
        $sent = $this->app->container->get(MailQueue::class)->run();
        self::assertGreaterThanOrEqual(1, $sent['alerts']);
        self::assertSame('sent', $this->db->fetchValue("SELECT status FROM stock_alerts WHERE email = 'mkt-waiting@example.test'"));
        self::assertStringContainsString("To: mkt-waiting@example.test\nReply-To: -\nSubject: Back in stock: Zz mkt jeans | PK Apparel", $this->mailLog());
    }

    public function testTheNewsletterAndBanners(): void
    {
        self::assertSame(200, $this->send('POST', '/v1/newsletter', ['email' => strtoupper(self::SUBSCRIBER)])->status());
        $token = (string) $this->db->fetchValue('SELECT token FROM newsletter_subscribers WHERE email = ?', [self::SUBSCRIBER]);
        self::assertStringContainsString("/newsletter/confirm?token={$token}", $this->mailLog());
        self::assertSame('invalid', $this->send('POST', '/v1/newsletter/confirm', ['token' => str_repeat('0', 32)])->decoded()['data']['status']);
        self::assertSame('confirmed', $this->send('POST', '/v1/newsletter/confirm', ['token' => $token])->decoded()['data']['status']);
        $before = substr_count($this->mailLog(), 'Subject: Confirm your subscription');
        $this->send('POST', '/v1/newsletter', ['email' => self::SUBSCRIBER]);
        self::assertSame($before, substr_count($this->mailLog(), 'Subject: Confirm your subscription'), 'Nothing is sent to an address that is subscribed');

        self::assertSame(['per_hour' => 4], $this->send('PUT', '/v1/admin/settings/newsletter', ['per_hour' => 4], $this->staff)->decoded()['data']);
        self::assertSame(['button_url' => 'A button needs both its text and its link.'], $this->send('POST', '/v1/admin/newsletters', ['subject' => 'Zz Eid sale', 'body' => 'Our Eid sale starts today.', 'button_label' => 'Shop'], $this->staff)->decoded()['error']['fields']);
        $draft = $this->send('POST', '/v1/admin/newsletters', ['subject' => 'Zz Eid sale', 'body' => "Our Eid sale starts today.\n\nUp to 30% off jeans.", 'button_label' => 'Shop the sale', 'button_url' => '/men'], $this->staff)->decoded()['data'];
        self::assertSame(['email' => self::STAFF], $this->send('POST', "/v1/admin/newsletters/{$draft['id']}/test", [], $this->staff)->decoded()['data']);
        self::assertStringContainsString('Subject: [Test] Zz Eid sale', $this->mailLog());

        $recipients = $this->send('POST', "/v1/admin/newsletters/{$draft['id']}/send", [], $this->staff)->decoded()['data']['recipients'];
        self::assertGreaterThanOrEqual(1, $recipients);
        self::assertSame(409, $this->send('PUT', "/v1/admin/newsletters/{$draft['id']}", ['subject' => 'Changed', 'body' => 'Too late to change it.'], $this->staff)->status());
        $this->db->execute('UPDATE newsletter_deliveries SET status = ? WHERE newsletter_id = ? AND subscriber_id <> (SELECT id FROM newsletter_subscribers WHERE email = ?)', ['skipped', $draft['id'], self::SUBSCRIBER]);
        $sent = $this->app->container->get(MailQueue::class)->run();
        self::assertSame(1, $sent['newsletters'], '4 an hour: one each quarter of an hour');
        $mail = $this->mailLog();
        $web = rtrim($this->app->config()->string('web.url'), '/');
        self::assertStringContainsString("To: " . self::SUBSCRIBER . "\nReply-To: mkt-shop@example.test\nSubject: Zz Eid sale\nList-Unsubscribe: <{$web}/newsletter/unsubscribe/one-click?token={$token}>", $mail);
        self::assertStringContainsString("Unsubscribe ({$web}/newsletter/unsubscribe?token={$token})", $mail);
        $listed = array_column($this->send('GET', '/v1/admin/newsletters', null, $this->staff)->decoded()['data']['newsletters'], null, 'id')[$draft['id']];
        self::assertSame(['sent', 1], [$listed['status'], $listed['sent']]);

        self::assertSame(204, $this->send('POST', '/v1/newsletter/unsubscribe', ['token' => $token])->status());
        self::assertSame('unsubscribed', $this->db->fetchValue('SELECT status FROM newsletter_subscribers WHERE email = ?', [self::SUBSCRIBER]));
        self::assertSame(404, $this->send('POST', '/v1/newsletter/unsubscribe', ['token' => str_repeat('a', 32)])->status());

        // Banners: an uploaded image, a title and a link to a page of the shop.
        $photo = $this->photo();
        $upload = $this->multipart('/v1/admin/uploads', ['folder' => 'banners'], ['file' => ['tmp_name' => $photo, 'name' => 'eid.jpg', 'error' => UPLOAD_ERR_OK, 'size' => filesize($photo)]], $this->staff);
        @unlink($photo);
        $image = $upload->decoded()['data']['path'];
        $this->uploads[] = $image;
        self::assertSame(['link' => 'Use a page of the shop, e.g. /men/jeans-pants, or an address starting with https://'], $this->send('POST', '/v1/admin/banners', ['image' => $image, 'title' => 'Zz Eid sale', 'link' => 'javascript:alert(1)'], $this->staff)->decoded()['error']['fields']);
        $banner = $this->send('POST', '/v1/admin/banners', ['image' => $image, 'title' => 'Zz Eid sale', 'text' => 'Up to 30% off', 'button_label' => 'Shop now', 'link' => '/men'], $this->staff)->decoded()['data'];
        $shown = array_column($this->send('GET', '/v1/banners')->decoded()['data'], null, 'id');
        self::assertSame(['Zz Eid sale', '/men', $image], [$shown[$banner['id']]['title'], $shown[$banner['id']]['link'], $shown[$banner['id']]['image']['path']]);
        $this->send('PUT', "/v1/admin/banners/{$banner['id']}", ['image' => $image, 'title' => 'Zz Eid sale', 'is_active' => false], $this->staff);
        self::assertArrayNotHasKey($banner['id'], array_column($this->send('GET', '/v1/banners')->decoded()['data'], null, 'id'), 'Switched off');
        self::assertSame(204, $this->send('DELETE', "/v1/admin/banners/{$banner['id']}", null, $this->staff)->status());
        self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/public/' . $image);
    }

    /** @param array<string, mixed> $code */
    private function code(array $code): void
    {
        $created = $this->send('POST', '/v1/admin/discount-codes', $code, $this->staff);
        self::assertSame(201, $created->status(), $created->body());
    }

    /** @return string the guest cart's token */
    private function add(string $product, string $color, string $size, ?string $cart = null): string
    {
        $added = $this->send('POST', '/v1/cart/items', ['product' => $product, 'color' => $color, 'size' => $size], null, $cart);
        self::assertSame(200, $added->status(), $added->body());

        return $cart ?? $added->decoded()['meta']['cart_token'];
    }

    private function applyCode(string $cart, string $code): Response
    {
        return $this->send('PUT', '/v1/cart/discount', ['code' => $code], null, $cart);
    }

    /** @return array{0: int, 1: string, 2: string} id, number and key of the new guest order */
    private function checkout(string $cart): array
    {
        $placed = $this->send('POST', '/v1/checkout', self::ADDRESS + ['email' => self::GUEST], null, $cart);
        self::assertSame(201, $placed->status(), $placed->body());
        ['order_no' => $orderNo, 'key' => $key] = $placed->decoded()['data'];

        return [(int) $this->db->fetchValue('SELECT id FROM orders WHERE order_no = ?', [$orderNo]), $orderNo, $key];
    }

    /** @param array<string, mixed> $details */
    private function step(int $orderId, string $step, array $details = []): void
    {
        $moved = $this->send('POST', "/v1/admin/orders/{$orderId}/steps", ['step' => $step] + $details, $this->staff);
        self::assertSame(200, $moved->status(), $moved->body());
    }

    /** A small JPEG in a temporary file. */
    private function photo(): string
    {
        $image = imagecreatetruecolor(60, 80);
        imagefill($image, 0, 0, imagecolorallocate($image, 40, 60, 110));
        $file = (string) tempnam(sys_get_temp_dir(), 'photo');
        imagejpeg($image, $file);

        return $file;
    }

    private function makeProducts(): void
    {
        $department = (int) $this->db->fetchValue("SELECT id FROM departments WHERE slug = 'men'");
        $jeansCategory = (int) $this->db->fetchValue("SELECT id FROM categories WHERE slug = 'jeans-pants'");
        $teeCategory = (int) $this->db->fetchValue("SELECT id FROM categories WHERE slug = 't-shirts'");
        foreach ([
            ['zz-mkt-jeans', 'Zz mkt jeans', $jeansCategory, 'waist', '["30","32"]', 300000, null, 'black', 'Black', ['32' => 5, '30' => 0]],
            ['zz-mkt-tee', 'Zz mkt tee', $teeCategory, 'letter', '["M"]', 150000, 100000, 'white', 'White', ['M' => 5]],
        ] as [$slug, $name, $category, $system, $sizes, $price, $sale, $colorSlug, $colorName, $stock]) {
            $product = $this->db->insert('products', [
                'slug' => $slug, 'name' => $name, 'department_id' => $department, 'category_id' => $category, 'description' => '',
                'size_system' => $system, 'sizes' => $sizes, 'price_paisa' => $price, 'sale_price_paisa' => $sale, 'status' => 'active',
            ]);
            $color = $this->db->insert('product_colors', ['product_id' => $product, 'name' => $colorName, 'slug' => $colorSlug]);
            $this->db->insert('product_images', ['product_id' => $product, 'color_id' => $color, 'path' => "uploads/products/{$slug}.jpg", 'alt' => $colorName, 'width' => 600, 'height' => 800]);
            foreach ($stock as $size => $pieces) {
                $this->variants["{$colorSlug}/{$size}"] = $this->db->insert('variants', ['product_id' => $product, 'color_id' => $color, 'size' => (string) $size, 'stock' => $pieces]);
            }
        }
    }

    private function mailLog(): string
    {
        return (string) @file_get_contents(dirname(__DIR__, 2) . '/storage/logs/mail-' . gmdate('Y-m-d') . '.log');
    }

    /** @param array<string, mixed>|null $body JSON body; for GET requests, the query string */
    private function send(string $method, string $path, ?array $body = null, ?string $token = null, ?string $cartToken = null): Response
    {
        $headers = $this->headers($token);
        if ($cartToken !== null) {
            $headers['x-cart-token'] = $cartToken;
        }
        if ($method === 'GET') {
            return $this->app->handle(new Request('GET', $path, $body ?? [], $headers));
        }
        $headers['content-type'] = 'application/json';

        return $this->app->handle(new Request($method, $path, [], $headers, $body === null ? '' : (string) json_encode($body)));
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $files
     */
    private function multipart(string $path, array $fields, array $files, ?string $token = null): Response
    {
        return $this->app->handle(new Request('POST', $path, [], $this->headers($token), '', $fields, $files));
    }

    /** @return array<string, string> */
    private function headers(?string $token): array
    {
        $headers = ['x-client-key' => $this->app->config()->string('client_key'), 'x-client-ip' => self::TEST_IP];
        if ($token !== null) {
            $headers['authorization'] = 'Bearer ' . $token;
        }

        return $headers;
    }

    private function cleanUp(): void
    {
        $this->db->execute('DELETE FROM orders WHERE email = ?', [self::GUEST]);
        $this->db->execute("DELETE FROM carts WHERE id IN (SELECT DISTINCT ci.cart_id FROM cart_items ci JOIN variants v ON v.id = ci.variant_id JOIN products p ON p.id = v.product_id WHERE p.slug LIKE 'zz-mkt-%')");
        $this->db->execute("DELETE FROM products WHERE slug LIKE 'zz-mkt-%'");
        $this->db->execute("DELETE FROM carts WHERE customer_id IS NULL AND id NOT IN (SELECT cart_id FROM cart_items)");
        $this->db->execute("DELETE FROM discount_codes WHERE code LIKE 'ZZ%'");
        $this->db->execute("DELETE FROM newsletters WHERE subject LIKE 'Zz %'");
        $this->db->execute("DELETE FROM newsletter_subscribers WHERE email LIKE 'mkt-%@example.test'");
        $this->db->execute("DELETE FROM banners WHERE title LIKE 'Zz %'");
        $this->db->execute("DELETE FROM auth_tokens WHERE user_type = 'customer' AND user_id IN (SELECT id FROM customers WHERE email = 'mkt-customer@example.test')");
        $this->db->execute("DELETE FROM customers WHERE email = 'mkt-customer@example.test'");
        $this->db->execute("DELETE FROM auth_tokens WHERE user_type = 'staff' AND user_id IN (SELECT id FROM staff_users WHERE email = ?)", [self::STAFF]);
        $this->db->execute('DELETE FROM staff_users WHERE email = ?', [self::STAFF]);
        $limiter = new RateLimiter($this->db);
        foreach (['signup:', 'checkout:', 'staff-login-ip:', 'discount:', 'newsletter:', 'stock-alert:'] as $prefix) {
            $limiter->clear($prefix . self::TEST_IP);
        }
        $limiter->clear('staff-login:' . self::STAFF);
    }
}
