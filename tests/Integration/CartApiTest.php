<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;

/**
 * The cart through App::handle, for guests and customers: stock limits, the states of lines whose product or stock
 * changed, and a guest's cart joining the account at login (real routes, real database).
 */
final class CartApiTest extends IntegrationTestCase
{
    private const TEST_IP = '192.0.2.81';

    private const EMAIL = 'cart-customer@example.test';

    private const PASSWORD = 'karachi winter 2026';

    /** @var array<string, int> variant ids by "colour/size" */
    private array $variants = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $this->makeProduct();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testAGuestCartWithinTheStock(): void
    {
        $first = $this->add(null, null, 'black', '32', 1);
        self::assertSame(200, $first->status(), $first->body());
        $token = $first->decoded()['meta']['cart_token'] ?? null;
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $token, 'A guest\'s first item starts a cart');
        self::assertArrayNotHasKey('cart_token', $this->add(null, $token, 'black', '32', 1)->decoded()['meta'] ?? [], 'Given once');

        $cart = $this->send('GET', '/v1/cart', null, null, $token)->decoded()['data'];
        self::assertSame(2, $cart['item_count']);
        self::assertSame(2 * 249900, $cart['subtotal_paisa']);
        self::assertTrue($cart['can_checkout']);
        self::assertSame(['slug' => 'zz-cart-jeans', 'name' => 'Zz cart jeans'], $cart['items'][0]['product']);
        self::assertSame('ok', $cart['items'][0]['state']);

        $tooMany = $this->add(null, $token, 'black', '32', 2);
        self::assertSame(422, $tooMany->status());
        self::assertSame('Only 3 left in this size, and 2 are already in your cart.', $tooMany->decoded()['error']['fields']['quantity']);
        self::assertSame('This size is sold out.', $this->add(null, $token, 'black', '34', 1)->decoded()['error']['fields']['size']);
        self::assertSame(422, $this->add(null, $token, 'hidden', '32', 1)->status(), 'Colours not shown cannot be added');
        self::assertSame(422, $this->add(null, $token, 'black', '40', 1)->status(), 'Sizes the product does not have');
        self::assertSame(404, $this->send('POST', '/v1/cart/items', ['product' => 'no-such-product', 'color' => 'black', 'size' => '32'], null, $token)->status());
        self::assertSame([], $this->send('GET', '/v1/cart', null, null, str_repeat('b', 64))->decoded()['data']['items'], 'Another token sees no cart');

        $lineId = $cart['items'][0]['id'];
        self::assertSame(422, $this->send('PUT', "/v1/cart/items/{$lineId}", ['quantity' => 4], null, $token)->status());
        self::assertSame(3, $this->send('PUT', "/v1/cart/items/{$lineId}", ['quantity' => 3], null, $token)->decoded()['data']['item_count']);
        self::assertSame([], $this->send('DELETE', "/v1/cart/items/{$lineId}", null, null, $token)->decoded()['data']['items']);
    }

    public function testLinesShowWhatChangedSinceTheyWereAdded(): void
    {
        $token = $this->add(null, null, 'black', '32', 3)->decoded()['meta']['cart_token'];
        $this->add(null, $token, 'blue', '30', 1);

        // Two pieces of black 32 were sold elsewhere; blue was taken out of the shop.
        $this->db->execute('UPDATE variants SET stock = 1 WHERE id = ?', [$this->variants['black/32']]);
        $this->db->execute("UPDATE product_colors SET is_active = 0 WHERE slug = 'blue' AND product_id = (SELECT id FROM products WHERE slug = 'zz-cart-jeans')");

        $cart = $this->send('GET', '/v1/cart', null, null, $token)->decoded()['data'];
        $states = array_column($cart['items'], 'state', 'size');
        self::assertSame(['32' => 'reduced', '30' => 'unavailable'], $states);
        self::assertSame(1, $cart['items'][0]['available']);
        self::assertFalse($cart['can_checkout'], 'Checkout waits until every line can be ordered');
        self::assertSame(0, $cart['subtotal_paisa']);

        $this->db->execute('UPDATE variants SET stock = 0 WHERE id = ?', [$this->variants['black/32']]);
        self::assertSame('sold_out', $this->send('GET', '/v1/cart', null, null, $token)->decoded()['data']['items'][0]['state']);
    }

    public function testAGuestCartJoinsTheAccountAtLogin(): void
    {
        $signup = $this->send('POST', '/v1/account/signup', ['name' => 'Cart Customer', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        $customer = $signup->decoded()['data']['token'];
        $this->add($customer, null, 'black', '32', 2);

        $guest = $this->add(null, null, 'black', '32', 2)->decoded()['meta']['cart_token'];
        $this->add(null, $guest, 'blue', '30', 1);

        $login = $this->send('POST', '/v1/account/login', ['email' => self::EMAIL, 'password' => self::PASSWORD, 'cart_token' => $guest]);
        self::assertSame(200, $login->status(), $login->body());
        $cart = $this->send('GET', '/v1/cart', null, $login->decoded()['data']['token'])->decoded()['data'];
        self::assertSame(['32' => 3, '30' => 1], array_column($cart['items'], 'quantity', 'size'), 'The same colour and size add up, to at most the stock');
        self::assertSame([], $this->send('GET', '/v1/cart', null, null, $guest)->decoded()['data']['items'], 'The guest cart is gone');
        self::assertSame(401, $this->send('GET', '/v1/cart', null, str_repeat('c', 64))->status(), 'An expired login is reported, not shown as a guest cart');
    }

    /** A product in the shop: black (32: 3 pieces, 34: none), blue (30: 5), and a hidden colour. */
    private function makeProduct(): void
    {
        $department = (int) $this->db->fetchValue("SELECT id FROM departments WHERE slug = 'men'");
        $category = (int) $this->db->fetchValue("SELECT id FROM categories WHERE slug = 'jeans-pants'");
        $product = $this->db->insert('products', [
            'slug' => 'zz-cart-jeans', 'name' => 'Zz cart jeans', 'department_id' => $department, 'category_id' => $category,
            'description' => '', 'size_system' => 'waist', 'sizes' => '["30","32","34"]', 'price_paisa' => 249900, 'status' => 'active',
        ]);
        foreach (['black' => ['32' => 3, '34' => 0, '30' => 0], 'blue' => ['30' => 5, '32' => 0, '34' => 0], 'hidden' => ['30' => 9, '32' => 9, '34' => 9]] as $slug => $stock) {
            $color = $this->db->insert('product_colors', ['product_id' => $product, 'name' => ucfirst($slug), 'slug' => $slug, 'is_active' => $slug === 'hidden' ? 0 : 1]);
            $this->db->insert('product_images', ['product_id' => $product, 'color_id' => $color, 'path' => "uploads/products/zz-{$slug}.jpg", 'alt' => $slug, 'width' => 600, 'height' => 800]);
            foreach ($stock as $size => $pieces) {
                $this->variants["{$slug}/{$size}"] = $this->db->insert('variants', ['product_id' => $product, 'color_id' => $color, 'size' => (string) $size, 'stock' => $pieces]);
            }
        }
    }

    private function add(?string $customerToken, ?string $cartToken, string $color, string $size, int $quantity): Response
    {
        return $this->send('POST', '/v1/cart/items', ['product' => 'zz-cart-jeans', 'color' => $color, 'size' => $size, 'quantity' => $quantity], $customerToken, $cartToken);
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
        $this->db->execute("DELETE FROM carts WHERE id IN (SELECT DISTINCT ci.cart_id FROM cart_items ci JOIN variants v ON v.id = ci.variant_id JOIN products p ON p.id = v.product_id WHERE p.slug = 'zz-cart-jeans')");
        $this->db->execute("DELETE FROM products WHERE slug = 'zz-cart-jeans'");
        $this->db->execute('DELETE FROM carts WHERE customer_id IS NULL AND id NOT IN (SELECT cart_id FROM cart_items)');
        $this->db->execute("DELETE FROM auth_tokens WHERE user_type = 'customer' AND user_id IN (SELECT id FROM customers WHERE email = ?)", [self::EMAIL]);
        $this->db->execute('DELETE FROM customers WHERE email = ?', [self::EMAIL]);
        $limiter = new RateLimiter($this->db);
        $limiter->clear('signup:' . self::TEST_IP);
        $limiter->clear('customer-login-ip:' . self::TEST_IP);
        $limiter->clear('customer-login:' . self::EMAIL);
    }
}
