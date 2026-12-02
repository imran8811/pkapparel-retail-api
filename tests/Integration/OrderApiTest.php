<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Models\Settings;
use App\Models\StaffUser;

/**
 * Checkout and orders through App::handle: guest and customer orders, cash on delivery with the delivery charge from
 * the settings, stock taken out under a lock, the order emails, and who can see an order (real routes, database).
 */
final class OrderApiTest extends IntegrationTestCase
{
    private const TEST_IP = '192.0.2.82';

    private const EMAIL = 'order-customer@example.test';

    private const GUEST = 'order-guest@example.test';

    private const STAFF = 'order-staff@example.test';

    private const PASSWORD = 'multan spring 2026';

    private const ADDRESS = ['name' => 'Sana Malik', 'phone' => '0321-7654321', 'line1' => 'Flat 4, Block B', 'line2' => 'Gulshan', 'city' => 'Karachi', 'postal_code' => '75300'];

    /** @var array<string, mixed> */
    private array $savedSettings = [];

    /** @var array<string, int> variant ids by "colour/size" */
    private array $variants = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $settings = $this->app->container->get(Settings::class);
        $this->savedSettings = ['contact' => $settings->get('contact'), 'delivery' => $settings->get('delivery')];
        $settings->set('contact', ['phone' => '0300-1111111', 'whatsapp' => null, 'email' => 'shop-orders@example.test']);
        $settings->set('delivery', ['fee_paisa' => 15000]);
        $this->makeProduct();
    }

    protected function tearDown(): void
    {
        $settings = $this->app->container->get(Settings::class);
        foreach ($this->savedSettings as $group => $value) {
            $settings->set($group, $value);
        }
        $this->cleanUp();
    }

    public function testAGuestOrdersCashOnDelivery(): void
    {
        self::assertSame('empty_cart', $this->checkout(self::ADDRESS + ['email' => self::GUEST])->decoded()['error']['code']);

        $token = $this->add(null, null, 'black', '32', 2)->decoded()['meta']['cart_token'];
        $cart = $this->send('GET', '/v1/cart', null, null, $token)->decoded()['data'];
        self::assertSame([499800, 15000, 514800], [$cart['subtotal_paisa'], $cart['delivery_paisa'], $cart['total_paisa']], 'The delivery charge is shown before checkout');

        $noEmail = $this->checkout(self::ADDRESS, null, $token);
        self::assertSame(422, $noEmail->status());
        self::assertArrayHasKey('email', $noEmail->decoded()['error']['fields'], 'A guest gives an email address for the order emails');
        $badAddress = $this->checkout(['city' => ''] + self::ADDRESS + ['email' => self::GUEST], null, $token);
        self::assertSame(422, $badAddress->status());

        $placed = $this->checkout(self::ADDRESS + ['email' => strtoupper(self::GUEST), 'note' => 'Please call before coming'], null, $token);
        self::assertSame(201, $placed->status(), $placed->body());
        ['order_no' => $orderNo, 'key' => $key] = $placed->decoded()['data'];
        self::assertMatchesRegularExpression('/^PK-\d{6}-\d{4}$/', $orderNo);

        self::assertSame(1, (int) $this->db->fetchValue('SELECT stock FROM variants WHERE id = ?', [$this->variants['black/32']]), 'Placing the order takes the pieces out of stock');
        $movement = $this->db->fetch("SELECT m.change_qty, m.reason, o.order_no FROM stock_movements m JOIN orders o ON o.id = m.order_id WHERE m.variant_id = ?", [$this->variants['black/32']]);
        self::assertSame(['change_qty' => -2, 'reason' => 'sold', 'order_no' => $orderNo], ['change_qty' => (int) $movement['change_qty'], 'reason' => $movement['reason'], 'order_no' => $movement['order_no']]);
        self::assertSame([], $this->send('GET', '/v1/cart', null, null, $token)->decoded()['data']['items'], 'The cart is emptied');

        $page = $this->send('GET', "/v1/orders/{$orderNo}", ['key' => $key]);
        self::assertSame(200, $page->status());
        $order = $page->decoded()['data'];
        self::assertSame(['placed', self::GUEST, 2, 499800, 15000, 514800, 'cod'], [$order['status'], $order['email'], $order['item_count'], $order['subtotal_paisa'], $order['delivery_paisa'], $order['total_paisa'], $order['payment_method']]);
        $item = $order['items'][0];
        unset($item['id']);
        self::assertSame(['product' => ['slug' => 'zz-order-jeans', 'name' => 'Zz order jeans'], 'color' => 'Black', 'size' => '32', 'image' => 'uploads/products/zz-black.jpg', 'price_paisa' => 249900, 'quantity' => 2, 'line_paisa' => 499800, 'returnable' => 0, 'review' => null], $item, 'Nothing to return or review before delivery');
        self::assertSame([true, null, false, []], [$order['can_cancel'], $order['return_deadline'], $order['returns_open'], $order['returns']]);
        self::assertSame(404, $this->send('GET', "/v1/orders/{$orderNo}", ['key' => str_repeat('0', 32)])->status(), 'Only with the key from the email');
        self::assertSame(404, $this->send('GET', "/v1/orders/{$orderNo}")->status());

        $mail = $this->mailLog();
        self::assertStringContainsString("To: " . self::GUEST . "\nReply-To: shop-orders@example.test\nSubject: Your order {$orderNo} | PK Apparel", $mail);
        self::assertStringContainsString("/orders/{$orderNo}?key={$key}", $mail);
        self::assertStringContainsString("To: shop-orders@example.test\nReply-To: " . self::GUEST . "\nSubject: New order {$orderNo}: Rs 5,148, Karachi", $mail);
    }

    public function testNothingIsOrderedWhenTheCartChanged(): void
    {
        $token = $this->add(null, null, 'black', '32', 3)->decoded()['meta']['cart_token'];
        $this->db->execute('UPDATE variants SET stock = 2 WHERE id = ?', [$this->variants['black/32']]);

        $changed = $this->checkout(self::ADDRESS + ['email' => self::GUEST], null, $token);
        self::assertSame(409, $changed->status());
        self::assertSame('cart_changed', $changed->decoded()['error']['code']);
        self::assertSame(2, (int) $this->db->fetchValue('SELECT stock FROM variants WHERE id = ?', [$this->variants['black/32']]));
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM orders WHERE email = ?', [self::GUEST]));
        self::assertCount(1, $this->send('GET', '/v1/cart', null, null, $token)->decoded()['data']['items'], 'The cart stays as it was');
    }

    public function testCustomersOrderWithTheirAddressesAndSeeTheirOrders(): void
    {
        $customer = $this->signup(self::EMAIL);
        $other = $this->signup('order-other@example.test');
        $saved = $this->send('POST', '/v1/account/addresses', self::ADDRESS, $customer)->decoded()['data'];
        $foreign = $this->send('POST', '/v1/account/addresses', self::ADDRESS, $other)->decoded()['data'];

        $this->add($customer, null, 'black', '32', 1);
        self::assertSame(422, $this->checkout(['address_id' => $foreign['id']], $customer)->status(), 'Only their own addresses');
        $first = $this->checkout(['address_id' => $saved['id'], 'email' => 'ignored@example.test'], $customer);
        self::assertSame(201, $first->status(), $first->body());
        $firstNo = $first->decoded()['data']['order_no'];

        $this->add($customer, null, 'black', '32', 1);
        $second = $this->checkout(['line1' => 'House 9, Street 1', 'save_address' => true] + self::ADDRESS, $customer);
        self::assertSame(201, $second->status(), $second->body());
        self::assertCount(2, $this->send('GET', '/v1/account/addresses', null, $customer)->decoded()['data'], 'A new address is saved when asked');

        $orders = $this->send('GET', '/v1/account/orders', null, $customer)->decoded()['data'];
        self::assertSame([$second->decoded()['data']['order_no'], $firstNo], array_column($orders, 'order_no'), 'Newest first');
        $detail = $this->send('GET', "/v1/account/orders/{$firstNo}", null, $customer)->decoded()['data'];
        self::assertSame(self::EMAIL, $detail['email'], 'A customer\'s order emails go to their account\'s address');
        self::assertSame(404, $this->send('GET', "/v1/account/orders/{$firstNo}", null, $other)->status());
        self::assertSame(1, (int) $this->db->fetchValue('SELECT stock FROM variants WHERE id = ?', [$this->variants['black/32']]), 'Each order took its piece');
    }

    public function testAGuestOrderJoinsTheAccountOnceTheEmailIsConfirmed(): void
    {
        $token = $this->add(null, null, 'blue', '30', 1)->decoded()['meta']['cart_token'];
        $orderNo = $this->checkout(self::ADDRESS + ['email' => self::GUEST], null, $token)->decoded()['data']['order_no'];

        $customer = $this->signup(self::GUEST);
        self::assertSame([], $this->send('GET', '/v1/account/orders', null, $customer)->decoded()['data'], 'Not before the address is confirmed');
        preg_match_all('#/verify-email\?token=([a-f0-9]{64})#', $this->mailLog(), $links);
        self::assertSame(200, $this->send('POST', '/v1/account/verify-email', ['token' => end($links[1])])->status());
        self::assertSame([$orderNo], array_column($this->send('GET', '/v1/account/orders', null, $customer)->decoded()['data'], 'order_no'));
    }

    public function testStaffSetTheDeliveryChargeAndSeeTheOrders(): void
    {
        $this->app->container->get(StaffUser::class)->create('Order Staff', self::STAFF, self::PASSWORD);
        $staff = $this->send('POST', '/v1/admin/auth/login', ['email' => self::STAFF, 'password' => self::PASSWORD])->decoded()['data']['token'];

        self::assertSame(422, $this->send('PUT', '/v1/admin/settings/delivery', ['fee_paisa' => -1], $staff)->status());
        self::assertSame(['fee_paisa' => 20000, 'free_over_paisa' => null], $this->send('PUT', '/v1/admin/settings/delivery', ['fee_paisa' => 20000], $staff)->decoded()['data']);

        $token = $this->add(null, null, 'blue', '30', 1)->decoded()['meta']['cart_token'];
        $orderNo = $this->checkout(self::ADDRESS + ['email' => self::GUEST], null, $token)->decoded()['data']['order_no'];

        $list = $this->send('GET', '/v1/admin/orders', ['q' => '0321-7654321'], $staff)->decoded();
        self::assertSame($orderNo, $list['data'][0]['order_no']);
        self::assertTrue($list['data'][0]['guest']);
        self::assertSame(249900 + 20000, $list['data'][0]['total_paisa'], 'The delivery charge staff set');
        $detail = $this->send('GET', "/v1/admin/orders/{$list['data'][0]['id']}", null, $staff)->decoded()['data'];
        self::assertSame(['line1' => 'Flat 4, Block B', 'line2' => 'Gulshan', 'city' => 'Karachi', 'postal_code' => '75300'], $detail['address']);
        self::assertSame(401, $this->send('GET', '/v1/admin/orders')->status());

        $history = $this->send('GET', '/v1/admin/products/' . $this->db->fetchValue("SELECT id FROM products WHERE slug = 'zz-order-jeans'") . '/stock-movements', null, $staff)->decoded()['data'];
        self::assertSame(['sold', $orderNo], [$history[0]['reason'], $history[0]['order_no']]);
    }

    /** A product in the shop: black (32: 3 pieces), blue (30: 5). */
    private function makeProduct(): void
    {
        $department = (int) $this->db->fetchValue("SELECT id FROM departments WHERE slug = 'men'");
        $category = (int) $this->db->fetchValue("SELECT id FROM categories WHERE slug = 'jeans-pants'");
        $product = $this->db->insert('products', [
            'slug' => 'zz-order-jeans', 'name' => 'Zz order jeans', 'department_id' => $department, 'category_id' => $category,
            'description' => '', 'size_system' => 'waist', 'sizes' => '["30","32"]', 'price_paisa' => 249900, 'status' => 'active',
        ]);
        foreach (['black' => ['32' => 3, '30' => 0], 'blue' => ['30' => 5, '32' => 0]] as $slug => $stock) {
            $color = $this->db->insert('product_colors', ['product_id' => $product, 'name' => ucfirst($slug), 'slug' => $slug]);
            $this->db->insert('product_images', ['product_id' => $product, 'color_id' => $color, 'path' => "uploads/products/zz-{$slug}.jpg", 'alt' => $slug, 'width' => 600, 'height' => 800]);
            foreach ($stock as $size => $pieces) {
                $this->variants["{$slug}/{$size}"] = $this->db->insert('variants', ['product_id' => $product, 'color_id' => $color, 'size' => (string) $size, 'stock' => $pieces]);
            }
        }
    }

    private function signup(string $email): string
    {
        $response = $this->send('POST', '/v1/account/signup', ['name' => 'Order Customer', 'email' => $email, 'password' => self::PASSWORD]);
        self::assertSame(201, $response->status(), $response->body());

        return $response->decoded()['data']['token'];
    }

    private function add(?string $customerToken, ?string $cartToken, string $color, string $size, int $quantity): Response
    {
        return $this->send('POST', '/v1/cart/items', ['product' => 'zz-order-jeans', 'color' => $color, 'size' => $size, 'quantity' => $quantity], $customerToken, $cartToken);
    }

    /** @param array<string, mixed> $body */
    private function checkout(array $body, ?string $customerToken = null, ?string $cartToken = null): Response
    {
        return $this->send('POST', '/v1/checkout', $body, $customerToken, $cartToken);
    }

    private function mailLog(): string
    {
        return (string) @file_get_contents(dirname(__DIR__, 2) . '/storage/logs/mail-' . gmdate('Y-m-d') . '.log');
    }

    /** @param array<string, mixed>|null $body JSON body; for GET requests, the query string */
    private function send(string $method, string $path, ?array $body = null, ?string $token = null, ?string $cartToken = null): Response
    {
        $headers = ['x-client-key' => $this->app->config()->string('client_key'), 'x-client-ip' => self::TEST_IP];
        if ($token !== null) {
            $headers['authorization'] = 'Bearer ' . $token;
        }
        if ($cartToken !== null) {
            $headers['x-cart-token'] = $cartToken;
        }
        if ($method === 'GET') {
            return $this->app->handle(new Request('GET', $path, $body ?? [], $headers));
        }
        $headers['content-type'] = 'application/json';

        return $this->app->handle(new Request($method, $path, [], $headers, $body === null ? '' : (string) json_encode($body)));
    }

    private function cleanUp(): void
    {
        $emails = [self::EMAIL, self::GUEST, 'order-other@example.test'];
        $marks = implode(', ', array_fill(0, count($emails), '?'));
        $this->db->execute("DELETE FROM orders WHERE email IN ({$marks})", $emails);
        $this->db->execute("DELETE FROM carts WHERE id IN (SELECT DISTINCT ci.cart_id FROM cart_items ci JOIN variants v ON v.id = ci.variant_id JOIN products p ON p.id = v.product_id WHERE p.slug = 'zz-order-jeans')");
        $this->db->execute("DELETE FROM products WHERE slug = 'zz-order-jeans'");
        $this->db->execute('DELETE FROM carts WHERE customer_id IS NULL AND id NOT IN (SELECT cart_id FROM cart_items)');
        $this->db->execute("DELETE FROM auth_tokens WHERE user_type = 'customer' AND user_id IN (SELECT id FROM customers WHERE email IN ({$marks}))", $emails);
        $this->db->execute("DELETE FROM customers WHERE email IN ({$marks})", $emails);
        $this->db->execute("DELETE FROM auth_tokens WHERE user_type = 'staff' AND user_id IN (SELECT id FROM staff_users WHERE email = ?)", [self::STAFF]);
        $this->db->execute('DELETE FROM staff_users WHERE email = ?', [self::STAFF]);
        $limiter = new RateLimiter($this->db);
        foreach (['signup:', 'checkout:', 'customer-login-ip:', 'staff-login-ip:'] as $prefix) {
            $limiter->clear($prefix . self::TEST_IP);
        }
    }
}
