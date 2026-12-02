<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Models\Settings;
use App\Models\StaffUser;
use App\Services\DailyJob;

/**
 * Order handling through App::handle: the steps staff take, cancelling, undelivered parcels, returns with refunds,
 * the customers list, reports and the daily clean-ups (real routes, real database; emails go to the mail log).
 */
final class OrderHandlingApiTest extends IntegrationTestCase
{
    private const TEST_IP = '192.0.2.83';

    private const GUEST = 'handling-guest@example.test';

    private const STAFF = 'handling-staff@example.test';

    private const PASSWORD = 'quetta autumn 2026';

    private const ADDRESS = ['name' => 'Ali Raza', 'phone' => '0333-1234567', 'line1' => 'House 7, Street 3', 'city' => 'Multan', 'email' => self::GUEST];

    private string $staff = '';

    /** @var array<string, mixed> */
    private array $savedSettings = [];

    /** @var array<string, int> */
    private array $variants = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $settings = $this->app->container->get(Settings::class);
        $this->savedSettings = ['contact' => $settings->get('contact'), 'delivery' => $settings->get('delivery')];
        $settings->set('contact', ['phone' => '0300-1111111', 'whatsapp' => null, 'email' => 'handling-shop@example.test']);
        $settings->set('delivery', ['fee_paisa' => 15000]);
        $this->makeProduct();
        $this->app->container->get(StaffUser::class)->create('Handling Staff', self::STAFF, self::PASSWORD);
        $this->staff = $this->send('POST', '/v1/admin/auth/login', ['email' => self::STAFF, 'password' => self::PASSWORD])->decoded()['data']['token'];
    }

    protected function tearDown(): void
    {
        $settings = $this->app->container->get(Settings::class);
        foreach ($this->savedSettings as $group => $value) {
            $settings->set($group, $value);
        }
        $this->cleanUp();
    }

    public function testTheStepsOfAnOrder(): void
    {
        [$id, $orderNo, $key] = $this->order(2);

        self::assertSame(409, $this->step($id, 'delivered')->status(), 'Not delivered before it ships');
        self::assertSame(200, $this->step($id, 'packed')->status());
        self::assertSame(422, $this->step($id, 'shipped')->status(), 'Shipping needs the courier');
        $shipped = $this->step($id, 'shipped', ['courier' => 'Leopards', 'tracking_no' => 'LP123456']);
        self::assertSame(200, $shipped->status(), $shipped->body());
        self::assertSame(409, $this->step($id, 'cancelled')->status(), 'A shipped order is not cancelled any more');
        $delivered = $this->step($id, 'delivered')->decoded()['data'];

        self::assertSame('delivered', $delivered['status']);
        self::assertSame(['Leopards', 'LP123456'], [$delivered['courier'], $delivered['tracking_no']]);
        self::assertSame(['placed', 'packed', 'shipped', 'delivered'], array_column($delivered['events'], 'event'));
        self::assertSame('Handling Staff', $delivered['events'][1]['by']);
        self::assertSame('Leopards, tracking number LP123456', $delivered['events'][2]['note']);
        self::assertNotNull($delivered['return_deadline']);

        $mail = $this->mailLog();
        self::assertStringContainsString("Subject: Your order is on its way ({$orderNo})", $mail);
        self::assertStringContainsString('We handed your order to Leopards, tracking number LP123456.', $mail);
        self::assertStringContainsString("Subject: Your order was delivered ({$orderNo})", $mail);
        self::assertStringContainsString("/orders/{$orderNo}?key={$key}", $mail, 'Later emails link to the order\'s page too');

        $note = $this->send('POST', "/v1/admin/orders/{$id}/notes", ['note' => 'Customer happy'], $this->staff)->decoded()['data'];
        self::assertSame('note', end($note['events'])['event']);
    }

    public function testCancelledAndUndeliveredOrdersPutTheirPiecesBack(): void
    {
        [$first, $firstNo, $firstKey] = $this->order(2);
        self::assertSame(3, $this->stock());

        // The customer cancels from the order's page while it is placed.
        self::assertSame(404, $this->send('POST', "/v1/orders/{$firstNo}/cancel", ['key' => str_repeat('0', 32)])->status());
        $cancelled = $this->send('POST', "/v1/orders/{$firstNo}/cancel", ['key' => $firstKey]);
        self::assertSame(200, $cancelled->status(), $cancelled->body());
        self::assertSame('cancelled', $cancelled->decoded()['data']['status']);
        self::assertSame(5, $this->stock(), 'The pieces are back in stock');
        self::assertSame('cancelled', $this->db->fetchValue('SELECT reason FROM stock_movements WHERE order_id = ? ORDER BY id DESC LIMIT 1', [$first]));
        self::assertStringContainsString("Subject: Order {$firstNo} cancelled by the customer", $this->mailLog());

        // Once packed, only staff can cancel.
        [$second, $secondNo, $secondKey] = $this->order(1);
        $this->step($second, 'packed');
        self::assertSame(409, $this->send('POST', "/v1/orders/{$secondNo}/cancel", ['key' => $secondKey])->status());
        self::assertSame('cancelled', $this->step($second, 'cancelled', ['reason' => 'Out of stock'])->decoded()['data']['status']);

        // A parcel that comes back.
        [$third] = $this->order(1);
        $this->step($third, 'shipped', ['courier' => 'TCS']);
        self::assertSame(4, $this->stock());
        self::assertSame('undelivered', $this->step($third, 'undelivered', ['reason' => 'Refused at the door'])->decoded()['data']['status']);
        self::assertSame(5, $this->stock());
    }

    public function testReturnsAndRefunds(): void
    {
        [$id, $orderNo, $key] = $this->order(3);
        $item = $this->send('GET', "/v1/orders/{$orderNo}", ['key' => $key])->decoded()['data']['items'][0];
        $request = fn (int $quantity) => $this->send('POST', "/v1/orders/{$orderNo}/returns", [
            'key' => $key, 'items' => [['id' => $item['id'], 'quantity' => $quantity]], 'reason' => 'Too small',
            'refund_method' => 'jazzcash', 'refund_account' => '0300-7654321', 'refund_name' => 'Ali Raza',
        ]);
        self::assertSame(409, $request(1)->status(), 'Only after delivery');

        $this->step($id, 'shipped', ['courier' => 'PostEx']);
        $this->step($id, 'delivered');
        self::assertSame(422, $request(4)->status(), 'At most the pieces received');
        $landline = $this->send('POST', "/v1/orders/{$orderNo}/returns", [
            'key' => $key, 'items' => [['id' => $item['id'], 'quantity' => 1]], 'reason' => 'Too small',
            'refund_method' => 'jazzcash', 'refund_account' => '042-35761234', 'refund_name' => 'Ali Raza',
        ]);
        self::assertSame(['refund_account' => 'Enter the mobile number of the account, e.g. 0300-1234567.'], $landline->decoded()['error']['fields'], 'Refunds go to mobile accounts');
        $requested = $request(2);
        self::assertSame(200, $requested->status(), $requested->body());
        $order = $requested->decoded()['data'];
        self::assertSame(1, $order['items'][0]['returnable'], 'One piece is left to return');
        $returnId = $order['returns'][0]['id'];
        self::assertSame(['requested', 499800], [$order['returns'][0]['status'], $order['returns'][0]['items_paisa']]);
        self::assertStringContainsString("Subject: Return request for {$orderNo}", $this->mailLog());

        self::assertSame(409, $this->send('POST', "/v1/admin/returns/{$returnId}/receive", [], $this->staff)->status(), 'Approved first');
        self::assertSame(204, $this->send('POST', "/v1/admin/returns/{$returnId}/approve", ['note' => 'Send them by TCS to our Lahore address.'], $this->staff)->status());
        self::assertStringContainsString('Send them by TCS to our Lahore address.', $this->mailLog());
        $stockBefore = $this->stock();
        self::assertSame(204, $this->send('POST', "/v1/admin/returns/{$returnId}/receive", [], $this->staff)->status());
        self::assertSame($stockBefore + 2, $this->stock(), 'Received pieces are back in stock');
        self::assertSame(422, $this->send('POST', "/v1/admin/returns/{$returnId}/refund", [], $this->staff)->status(), 'The amount is needed');
        self::assertSame(204, $this->send('POST', "/v1/admin/returns/{$returnId}/refund", ['refund_paisa' => 499800, 'reference' => 'JC987654'], $this->staff)->status());
        self::assertStringContainsString('We sent Rs 4,998 by JazzCash to 0300-7654321.', $this->mailLog());

        $queue = $this->send('GET', '/v1/admin/returns', ['status' => 'refunded'], $this->staff)->decoded();
        self::assertSame($orderNo, $queue['data'][0]['order_no']);
        $events = array_column($this->send('GET', "/v1/admin/orders/{$id}", null, $this->staff)->decoded()['data']['events'], 'event');
        self::assertSame(['return_requested', 'return_approved', 'return_received', 'refunded'], array_slice($events, -4));

        // A rejected return frees its pieces; after 7 days no return can be asked.
        $second = $request(1)->decoded()['data']['returns'][1]['id'];
        self::assertSame(422, $this->send('POST', "/v1/admin/returns/{$second}/reject", [], $this->staff)->status(), 'Rejecting needs a reason for the customer');
        self::assertSame(204, $this->send('POST', "/v1/admin/returns/{$second}/reject", ['note' => 'Worn and washed'], $this->staff)->status());
        $this->db->execute('UPDATE orders SET delivered_at = UTC_TIMESTAMP() - INTERVAL 8 DAY WHERE id = ?', [$id]);
        self::assertSame('returns_closed', $request(1)->decoded()['error']['code']);
    }

    public function testCustomersHandleTheirOwnOrdersOnly(): void
    {
        $owner = $this->send('POST', '/v1/account/signup', ['name' => 'Handling Owner', 'email' => 'handling-owner@example.test', 'password' => self::PASSWORD])->decoded()['data']['token'];
        $other = $this->send('POST', '/v1/account/signup', ['name' => 'Handling Other', 'email' => 'handling-other@example.test', 'password' => self::PASSWORD])->decoded()['data']['token'];
        $place = function () use ($owner): string {
            $this->send('POST', '/v1/cart/items', ['product' => 'zz-handling-jeans', 'color' => 'black', 'size' => '32', 'quantity' => 1], $owner);
            $placed = $this->send('POST', '/v1/checkout', self::ADDRESS, $owner);
            self::assertSame(201, $placed->status(), $placed->body());

            return $placed->decoded()['data']['order_no'];
        };

        $first = $place();
        self::assertSame(404, $this->send('POST', "/v1/account/orders/{$first}/cancel", [], $other)->status(), 'Not another customer\'s order');
        $cancelled = $this->send('POST', "/v1/account/orders/{$first}/cancel", [], $owner)->decoded()['data'];
        self::assertSame(['cancelled', false], [$cancelled['status'], $cancelled['can_cancel']]);

        $second = $place();
        $id = (int) $this->db->fetchValue('SELECT id FROM orders WHERE order_no = ?', [$second]);
        $this->step($id, 'shipped', ['courier' => 'TCS']);
        $this->step($id, 'delivered');
        $itemId = $this->send('GET', "/v1/account/orders/{$second}", null, $owner)->decoded()['data']['items'][0]['id'];
        $return = ['items' => [['id' => $itemId, 'quantity' => 1]], 'reason' => 'Wrong colour', 'refund_method' => 'easypaisa', 'refund_account' => '0345-1112223', 'refund_name' => 'Handling Owner'];
        self::assertSame(404, $this->send('POST', "/v1/account/orders/{$second}/returns", $return, $other)->status());
        $requested = $this->send('POST', "/v1/account/orders/{$second}/returns", $return, $owner)->decoded()['data'];
        self::assertSame(['requested', 'easypaisa', 0], [$requested['returns'][0]['status'], $requested['returns'][0]['refund_method'], $requested['items'][0]['returnable']]);
    }

    public function testCustomersReportsAndTheDailyJob(): void
    {
        $customer = $this->send('POST', '/v1/account/signup', ['name' => 'Handling Customer', 'email' => 'handling-customer@example.test', 'password' => self::PASSWORD])->decoded()['data'];
        [$id] = $this->order(2);
        $this->step($id, 'shipped', ['courier' => 'TCS']);
        $this->step($id, 'delivered');

        $list = $this->send('GET', '/v1/admin/customers', ['q' => 'handling-customer'], $this->staff)->decoded()['data'];
        self::assertSame('handling-customer@example.test', $list[0]['email']);
        self::assertSame(204, $this->send('PUT', "/v1/admin/customers/{$list[0]['id']}", ['status' => 'blocked'], $this->staff)->status());
        self::assertSame(401, $this->send('GET', '/v1/account', null, $customer['token'])->status(), 'A blocked account is logged out');

        $report = $this->send('GET', '/v1/admin/reports', ['days' => 7], $this->staff)->decoded()['data'];
        self::assertGreaterThanOrEqual(1, $report['summary']['delivered']);
        self::assertContains('zz-handling-jeans', array_column($report['best_sellers'], 'slug'));
        self::assertContains('Multan', array_column($report['by_city'], 'city'));
        self::assertContains('Zz handling jeans', array_column($report['low_stock'], 'product_name'), '3 pieces left of 5 is not low, but the sold-out size is');
        self::assertSame(422, $this->send('GET', '/v1/admin/reports', ['days' => 5], $this->staff)->status());

        $old = $this->db->insert('carts', ['token_hash' => hash('sha256', 'old-guest-cart')]);
        $this->db->execute('UPDATE carts SET updated_at = UTC_TIMESTAMP() - INTERVAL 31 DAY WHERE id = ?', [$old]);
        $done = $this->app->container->get(DailyJob::class)->run();
        self::assertGreaterThanOrEqual(1, $done['guest carts']);
        self::assertNull($this->db->fetchValue('SELECT id FROM carts WHERE id = ?', [$old]));
    }

    /** @return array{0: int, 1: string, 2: string} id, number and key of a new guest order of black 32 */
    private function order(int $quantity): array
    {
        $token = $this->send('POST', '/v1/cart/items', ['product' => 'zz-handling-jeans', 'color' => 'black', 'size' => '32', 'quantity' => $quantity])->decoded()['meta']['cart_token'];
        $placed = $this->send('POST', '/v1/checkout', self::ADDRESS, null, $token);
        self::assertSame(201, $placed->status(), $placed->body());
        ['order_no' => $orderNo, 'key' => $key] = $placed->decoded()['data'];

        return [(int) $this->db->fetchValue('SELECT id FROM orders WHERE order_no = ?', [$orderNo]), $orderNo, $key];
    }

    /** @param array<string, mixed> $details */
    private function step(int $orderId, string $step, array $details = []): Response
    {
        return $this->send('POST', "/v1/admin/orders/{$orderId}/steps", ['step' => $step] + $details, $this->staff);
    }

    private function stock(): int
    {
        return (int) $this->db->fetchValue('SELECT stock FROM variants WHERE id = ?', [$this->variants['black/32']]);
    }

    private function makeProduct(): void
    {
        $department = (int) $this->db->fetchValue("SELECT id FROM departments WHERE slug = 'men'");
        $category = (int) $this->db->fetchValue("SELECT id FROM categories WHERE slug = 'jeans-pants'");
        $product = $this->db->insert('products', [
            'slug' => 'zz-handling-jeans', 'name' => 'Zz handling jeans', 'department_id' => $department, 'category_id' => $category,
            'description' => '', 'size_system' => 'waist', 'sizes' => '["30","32"]', 'price_paisa' => 249900, 'status' => 'active',
        ]);
        $color = $this->db->insert('product_colors', ['product_id' => $product, 'name' => 'Black', 'slug' => 'black']);
        $this->db->insert('product_images', ['product_id' => $product, 'color_id' => $color, 'path' => 'uploads/products/zz-black.jpg', 'alt' => 'black', 'width' => 600, 'height' => 800]);
        $this->variants['black/32'] = $this->db->insert('variants', ['product_id' => $product, 'color_id' => $color, 'size' => '32', 'stock' => 5]);
        $this->variants['black/30'] = $this->db->insert('variants', ['product_id' => $product, 'color_id' => $color, 'size' => '30', 'stock' => 0]);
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
        $this->db->execute("DELETE FROM orders WHERE email IN (?, 'handling-owner@example.test')", [self::GUEST]);
        $this->db->execute("DELETE FROM carts WHERE id IN (SELECT DISTINCT ci.cart_id FROM cart_items ci JOIN variants v ON v.id = ci.variant_id JOIN products p ON p.id = v.product_id WHERE p.slug = 'zz-handling-jeans')");
        $this->db->execute("DELETE FROM products WHERE slug = 'zz-handling-jeans'");
        $this->db->execute('DELETE FROM carts WHERE customer_id IS NULL AND id NOT IN (SELECT cart_id FROM cart_items)');
        $customers = "'handling-customer@example.test', 'handling-owner@example.test', 'handling-other@example.test'";
        $this->db->execute("DELETE FROM auth_tokens WHERE user_type = 'customer' AND user_id IN (SELECT id FROM customers WHERE email IN ({$customers}))");
        $this->db->execute("DELETE FROM carts WHERE customer_id IN (SELECT id FROM customers WHERE email IN ({$customers}))");
        $this->db->execute("DELETE FROM customers WHERE email IN ({$customers})");
        $this->db->execute("DELETE FROM auth_tokens WHERE user_type = 'staff' AND user_id IN (SELECT id FROM staff_users WHERE email = ?)", [self::STAFF]);
        $this->db->execute('DELETE FROM staff_users WHERE email = ?', [self::STAFF]);
        $limiter = new RateLimiter($this->db);
        foreach (['signup:', 'checkout:', 'staff-login-ip:'] as $prefix) {
            $limiter->clear($prefix . self::TEST_IP);
        }
        $limiter->clear('staff-login:' . self::STAFF);
    }
}
