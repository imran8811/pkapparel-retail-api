<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Models\StaffUser;

/**
 * The catalog through App::handle: departments and categories, products, colours with photos, stock and the shop's
 * views of them (real routes, real database). Everything made here has names starting with "Zz test".
 */
final class CatalogApiTest extends IntegrationTestCase
{
    private const TEST_IP = '192.0.2.79';

    private const EMAIL = 'catalog-tester@example.test';

    private const PASSWORD = 'correct horse battery';

    private string $token = '';

    /** @var list<string> uploaded files to delete */
    private array $uploads = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $this->app->container->get(StaffUser::class)->create('Catalog Tester', self::EMAIL, self::PASSWORD);
        $login = $this->send('POST', '/v1/admin/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertSame(200, $login->status(), $login->body());
        $this->token = $login->decoded()['data']['token'];
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        foreach ($this->uploads as $path) {
            @unlink(dirname(__DIR__, 2) . '/public/' . $path);
        }
    }

    public function testAProductGoesFromDraftToTheShopWithItsStock(): void
    {
        $product = $this->createProduct('Zz test slim jeans', ['30', '32', '34']);
        self::assertSame('draft', $product['status']);
        self::assertSame('zz-test-slim-jeans', $product['slug']);
        self::assertSame(['30', '32', '34'], $product['sizes']);
        self::assertSame('waist', $product['size_system'], 'Jeans pants use waist sizes by default');
        self::assertNull($this->publicCard($product['slug']), 'A draft is not in the shop');

        // Not in the shop without a colour with a photo.
        $early = $this->send('PUT', "/v1/admin/products/{$product['id']}", $this->productBody('Zz test slim jeans', ['30', '32', '34'], 'active'));
        self::assertSame(422, $early->status());
        self::assertArrayHasKey('status', $early->decoded()['error']['fields']);

        $color = $this->addColor($product['id'], 'Mid blue');
        $shown = $this->send('PUT', "/v1/admin/products/{$product['id']}", $this->productBody('Zz test slim jeans', ['30', '32', '34'], 'active'));
        self::assertSame(200, $shown->status(), $shown->body());
        $admin = $shown->decoded()['data'];
        self::assertSame([['size' => '30', 'stock' => 0], ['size' => '32', 'stock' => 0], ['size' => '34', 'stock' => 0]], $admin['colors'][0]['stock'], 'A new colour has every size, with no stock');

        // In the shop, sold out until stock arrives.
        $card = $this->publicCard($product['slug']);
        self::assertNotNull($card);
        self::assertTrue($card['sold_out']);
        self::assertSame(250000, $card['price_paisa']);

        $received = $this->send('POST', "/v1/admin/product-colors/{$color['id']}/stock", ['reason' => 'received', 'quantities' => ['30' => 5, '32' => 2, '34' => ''], 'note' => 'First delivery']);
        self::assertSame(200, $received->status(), $received->body());
        self::assertEquals(['30' => 5, '32' => 2, '34' => 0], $received->decoded()['data']['stock']);

        $card = $this->publicCard($product['slug']);
        self::assertFalse($card['sold_out']);
        self::assertSame(['30', '32'], $card['sizes_in_stock']);

        $page = $this->send('GET', "/v1/products/{$product['slug']}")->decoded()['data'];
        self::assertSame(['size' => '34', 'in_stock' => false], $page['colors'][0]['sizes'][2]);
        self::assertSame('Fit', $page['specs'][0]['label']);
        self::assertSame('Slim', $page['specs'][0]['value']);
        self::assertArrayNotHasKey('stock', $page['colors'][0], 'The shop never shows how many pieces are left');

        // Counting sets the stock; damaged pieces cannot be more than the stock.
        $counted = $this->send('POST', "/v1/admin/product-colors/{$color['id']}/stock", ['reason' => 'counted', 'quantities' => ['30' => 3, '32' => 2]]);
        self::assertSame(1, $counted->decoded()['data']['changed'], 'Only the size whose count differs changes');
        $tooMany = $this->send('POST', "/v1/admin/product-colors/{$color['id']}/stock", ['reason' => 'damaged', 'quantities' => ['32' => 5]]);
        self::assertSame(422, $tooMany->status());
        self::assertSame('Only 2 in stock.', $tooMany->decoded()['error']['fields']['quantities.32']);
        $nothing = $this->send('POST', "/v1/admin/product-colors/{$color['id']}/stock", ['reason' => 'received', 'quantities' => ['30' => 0]]);
        self::assertSame(422, $nothing->status());
        $unknown = $this->send('POST', "/v1/admin/product-colors/{$color['id']}/stock", ['reason' => 'received', 'quantities' => ['40' => 1]]);
        self::assertSame(422, $unknown->status());
        self::assertSame(200, $this->send('POST', "/v1/admin/product-colors/{$color['id']}/stock", ['reason' => 'damaged', 'quantities' => ['32' => 2], 'note' => 'Torn'])->status());

        $history = $this->send('GET', "/v1/admin/products/{$product['id']}/stock-movements")->decoded()['data'];
        self::assertSame(['damaged', 'counted', 'received', 'received'], array_column($history, 'reason'), 'Newest first');
        self::assertSame([-2, -2, 2, 5], array_column($history, 'change'));
        self::assertSame('Catalog Tester', $history[0]['staff']);
        self::assertSame('Torn', $history[0]['note']);

        // A size with stock stays until its stock is 0.
        $remove = $this->send('PUT', "/v1/admin/products/{$product['id']}", $this->productBody('Zz test slim jeans', ['32', '34'], 'active'));
        self::assertSame(422, $remove->status());
        self::assertStringContainsString('30 (3 in stock)', $remove->decoded()['error']['fields']['sizes']);
        $this->send('POST', "/v1/admin/product-colors/{$color['id']}/stock", ['reason' => 'counted', 'quantities' => ['30' => 0]]);
        $removed = $this->send('PUT', "/v1/admin/products/{$product['id']}", $this->productBody('Zz test slim jeans', ['32', '34', '36'], 'active'));
        self::assertSame(200, $removed->status(), $removed->body());
        self::assertSame(['32', '34', '36'], array_column($removed->decoded()['data']['colors'][0]['stock'], 'size'));
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM variants WHERE product_id = ? AND size = '30'", [$product['id']]));
    }

    public function testTheShopKeepsAShownColourAndStockIsNeverDeletedByMistake(): void
    {
        $product = $this->createProduct('Zz test cargo', ['30', '32'], 'cargo-trousers');
        $color = $this->addColor($product['id'], 'Olive');
        $this->send('PUT', "/v1/admin/products/{$product['id']}", $this->productBody('Zz test cargo', ['30', '32'], 'active', 'cargo-trousers'));

        $hide = $this->send('PUT', "/v1/admin/product-colors/{$color['id']}", ['name' => 'Olive', 'is_active' => false]);
        self::assertSame(422, $hide->status(), 'The only shown colour of a product in the shop stays');
        $noPhotos = $this->send('PUT', "/v1/admin/product-colors/{$color['id']}", ['name' => 'Olive', 'images' => []]);
        self::assertSame(422, $noPhotos->status());

        $this->send('POST', "/v1/admin/product-colors/{$color['id']}/stock", ['reason' => 'received', 'quantities' => ['30' => 4]]);
        $second = $this->addColor($product['id'], 'Olive');
        self::assertSame('olive-2', $second['slug'], 'Colour addresses stay unique within a product');

        $deleteColor = $this->send('DELETE', "/v1/admin/product-colors/{$color['id']}");
        self::assertSame(409, $deleteColor->status());
        self::assertSame('has_stock', $deleteColor->decoded()['error']['code']);
        $deleteProduct = $this->send('DELETE', "/v1/admin/products/{$product['id']}");
        self::assertSame(409, $deleteProduct->status());

        self::assertSame(204, $this->send('DELETE', "/v1/admin/product-colors/{$second['id']}")->status(), 'A colour without stock can go');

        $archived = $this->send('PUT', "/v1/admin/products/{$product['id']}", $this->productBody('Zz test cargo', ['30', '32'], 'archived', 'cargo-trousers'));
        self::assertSame(200, $archived->status());
        self::assertNull($this->publicCard($product['slug']));
        self::assertSame(404, $this->send('GET', "/v1/products/{$product['slug']}")->status());
    }

    public function testSectionsSearchAndRelatedProducts(): void
    {
        $first = $this->createProduct('Zz test straight jeans', ['30', '32']);
        $second = $this->createProduct('Zz test straight jeans', ['30', '32']);
        self::assertSame('zz-test-straight-jeans-2', $second['slug'], 'Product addresses stay unique');
        foreach ([$first, $second] as $product) {
            $this->addColor($product['id'], 'Ice blue');
            $this->send('PUT', "/v1/admin/products/{$product['id']}", $this->productBody('Zz test straight jeans', ['30', '32'], 'active'));
        }

        $men = $this->department('men', $this->send('GET', '/v1/shop/sections')->decoded()['data']['departments']);
        $jeans = array_values(array_filter($men['categories'], static fn (array $c): bool => $c['slug'] === 'jeans-pants'))[0] ?? null;
        self::assertNotNull($jeans, 'A category shows in its department once it has a product there');
        self::assertGreaterThanOrEqual(2, $jeans['product_count']);

        $byColour = $this->send('GET', '/v1/products', ['q' => 'ice blue'])->decoded()['data'];
        self::assertContains($first['slug'], array_column($byColour, 'slug'), 'Search finds colour names');
        $byCategory = $this->send('GET', '/v1/products', ['q' => 'jeans pants', 'department' => 'men'])->decoded()['data'];
        self::assertContains($second['slug'], array_column($byCategory, 'slug'), 'and category names');
        self::assertSame([], $this->send('GET', '/v1/products', ['department' => 'nowhere'])->decoded()['data']);

        $page = $this->send('GET', "/v1/products/{$first['slug']}")->decoded()['data'];
        self::assertContains($second['slug'], array_column($page['related'], 'slug'));
        self::assertNotContains($first['slug'], array_column($page['related'], 'slug'));
        self::assertSame(['slug' => 'men', 'name' => 'Men', 'possessive' => "Men's"], $page['department']);
    }

    public function testDepartmentsAndCategories(): void
    {
        $created = $this->send('POST', '/v1/admin/departments', ['name' => 'Zz test kids']);
        self::assertSame(201, $created->status(), $created->body());
        $kids = $created->decoded()['data'];
        self::assertSame('zz-test-kids', $kids['slug']);
        self::assertSame("Zz test kids'", $kids['possessive']);

        $renamed = $this->send('PUT', "/v1/admin/departments/{$kids['id']}", ['name' => 'Zz test children', 'possessive' => "Zz test children's"]);
        self::assertSame('zz-test-kids', $renamed->decoded()['data']['slug'], 'The address stays when the name changes');

        $reserved = $this->send('POST', '/v1/admin/departments', ['name' => 'Admin']);
        self::assertSame(422, $reserved->status(), 'A department cannot take one of the website\'s own addresses');
        self::assertSame(422, $this->send('POST', '/v1/admin/departments', ['name' => 'men'])->status(), 'Names are unique');

        $product = $this->createProduct('Zz test kids jeans', ['26', '28']);
        $this->send('PUT', "/v1/admin/products/{$product['id']}", ['department_id' => $kids['id']] + $this->productBody('Zz test kids jeans', ['26', '28']));
        $inUse = $this->send('DELETE', "/v1/admin/departments/{$kids['id']}");
        self::assertSame(409, $inUse->status());
        $this->send('DELETE', "/v1/admin/products/{$product['id']}");
        self::assertSame(204, $this->send('DELETE', "/v1/admin/departments/{$kids['id']}")->status());

        $category = $this->send('POST', '/v1/admin/categories', ['name' => 'Zz test cargo shorts', 'kind' => 'jeans-short'])->decoded()['data'];
        $shorts = $this->createProduct('Zz test cargo shorts', ['30'], $category['slug']);
        self::assertSame('waist', $shorts['size_system']);
        $toTops = $this->send('PUT', "/v1/admin/categories/{$category['id']}", ['name' => 'Zz test cargo shorts', 'kind' => 't-shirt']);
        self::assertSame(422, $toTops->status(), 'T-shirts have no waist sizes, which a product of the category uses');
        self::assertSame(200, $this->send('PUT', "/v1/admin/categories/{$category['id']}", ['name' => 'Zz test cargo shorts', 'kind' => 'cargo-trouser'])->status());
    }

    public function testSizeChartsAndUploads(): void
    {
        $chart = $this->send('POST', '/v1/admin/size-charts', [
            'name' => 'Zz test jeans chart',
            'size_system' => 'waist',
            'unit' => 'in',
            'measurements' => ['Waist', 'Inseam'],
            'size_rows' => [['size' => '32', 'values' => ['32', '32']], ['size' => 'W30', 'values' => ['30', '32']]],
        ]);
        self::assertSame(201, $chart->status(), $chart->body());
        self::assertSame(['30', '32'], array_column($chart->decoded()['data']['size_rows'], 'size'), 'Rows are written and ordered like the sizes');
        $chartId = $chart->decoded()['data']['id'];

        $product = $this->createProduct('Zz test chart jeans', ['30', '32']);
        $this->addColor($product['id'], 'Black');
        $body = ['size_chart_id' => $chartId] + $this->productBody('Zz test chart jeans', ['30', '32'], 'active');
        self::assertSame(200, $this->send('PUT', "/v1/admin/products/{$product['id']}", $body)->status());
        $page = $this->send('GET', "/v1/products/{$product['slug']}")->decoded()['data'];
        self::assertSame(['Waist', 'Inseam'], $page['size_chart']['measurements']);

        $letters = $this->send('POST', '/v1/admin/size-charts', ['name' => 'Zz test tops chart', 'size_system' => 'letter', 'unit' => 'cm', 'measurements' => ['Chest'], 'size_rows' => [['size' => 'm', 'values' => ['52']]]]);
        $wrongChart = $this->send('PUT', "/v1/admin/products/{$product['id']}", ['size_chart_id' => $letters->decoded()['data']['id']] + $body);
        self::assertSame(422, $wrongChart->status(), 'A product can only use a chart of its own sizes');

        $notImage = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($notImage, 'not an image');
        $refused = $this->upload($notImage, 'notes.txt');
        self::assertSame(422, $refused->status());
        unlink($notImage);
    }

    /** @return array<string, mixed> */
    private function createProduct(string $name, array $sizes, string $category = 'jeans-pants'): array
    {
        $response = $this->send('POST', '/v1/admin/products', $this->productBody($name, $sizes, null, $category));
        self::assertSame(201, $response->status(), $response->body());

        return $response->decoded()['data'];
    }

    /** @return array<string, mixed> */
    private function productBody(string $name, array $sizes, ?string $status = null, string $category = 'jeans-pants'): array
    {
        $ids = fn (string $table, string $slug): int => (int) $this->db->fetchValue("SELECT id FROM {$table} WHERE slug = ?", [$slug]);

        return array_filter([
            'name' => $name,
            'department_id' => $ids('departments', 'men'),
            'category_id' => $ids('categories', $category),
            'specs' => ['fit' => 'Slim', 'rise' => 'Mid rise'],
            'description' => 'Five pockets.',
            'sizes' => $sizes,
            'price_paisa' => 250000,
            'status' => $status,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, mixed> */
    private function addColor(int $productId, string $name): array
    {
        $image = imagecreatetruecolor(40, 60);
        imagefill($image, 0, 0, imagecolorallocate($image, 70, 110, 170));
        $file = tempnam(sys_get_temp_dir(), 'photo');
        imagejpeg($image, $file);
        $upload = $this->upload($file, 'zz-test-photo.jpg');
        unlink($file);
        self::assertSame(201, $upload->status(), $upload->body());
        $path = $upload->decoded()['data']['path'];
        $this->uploads[] = $path;

        $response = $this->send('POST', "/v1/admin/products/{$productId}/colors", ['name' => $name, 'hex' => '#4A6FA5', 'images' => [['path' => $path, 'alt' => "{$name} front"]]]);
        self::assertSame(201, $response->status(), $response->body());
        self::assertSame('#4a6fa5', $response->decoded()['data']['hex']);

        return $response->decoded()['data'];
    }

    private function upload(string $file, string $name): Response
    {
        $headers = ['x-client-key' => $this->app->config()->string('client_key'), 'x-client-ip' => self::TEST_IP, 'authorization' => 'Bearer ' . $this->token];
        $files = ['file' => ['tmp_name' => $file, 'name' => $name, 'error' => UPLOAD_ERR_OK, 'size' => filesize($file)]];

        return $this->app->handle(new Request('POST', '/v1/admin/uploads', [], $headers, '', ['folder' => 'products'], $files));
    }

    /** @return array<string, mixed>|null The product's card in the shop's list of men's products. */
    private function publicCard(string $slug): ?array
    {
        foreach ($this->send('GET', '/v1/products', ['department' => 'men'])->decoded()['data'] as $card) {
            if ($card['slug'] === $slug) {
                return $card;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $departments
     * @return array<string, mixed>
     */
    private function department(string $slug, array $departments): array
    {
        return array_values(array_filter($departments, static fn (array $d): bool => $d['slug'] === $slug))[0];
    }

    /** @param array<string, mixed>|null $body JSON body; for GET requests, the query string */
    private function send(string $method, string $path, ?array $body = null): Response
    {
        $headers = ['x-client-key' => $this->app->config()->string('client_key'), 'x-client-ip' => self::TEST_IP];
        if ($this->token !== '') {
            $headers['authorization'] = 'Bearer ' . $this->token;
        }
        if ($method === 'GET') {
            return $this->app->handle(new Request('GET', $path, $body ?? [], $headers));
        }
        $headers['content-type'] = 'application/json';

        return $this->app->handle(new Request($method, $path, [], $headers, $body === null ? '' : (string) json_encode($body)));
    }

    private function cleanUp(): void
    {
        $this->db->execute("DELETE FROM products WHERE slug LIKE 'zz-test%'");
        $this->db->execute("DELETE FROM departments WHERE slug LIKE 'zz-test%'");
        $this->db->execute("DELETE FROM categories WHERE slug LIKE 'zz-test%'");
        $this->db->execute("DELETE FROM size_charts WHERE name LIKE 'Zz test%'");
        $this->db->execute("DELETE FROM auth_tokens WHERE user_type = 'staff' AND user_id IN (SELECT id FROM staff_users WHERE email = ?)", [self::EMAIL]);
        $this->db->execute('DELETE FROM staff_users WHERE email = ?', [self::EMAIL]);
        (new RateLimiter($this->db))->clear('staff-login-ip:' . self::TEST_IP);
    }
}
