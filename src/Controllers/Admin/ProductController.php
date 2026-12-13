<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Text;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Category;
use App\Models\Department;
use App\Models\Product;
use App\Models\ProductColor;
use App\Models\ProductTypes;
use App\Models\SizeChart;
use App\Models\Variant;
use App\Services\ProductVariations;
use App\Services\Stock;

/**
 * Products. The admin's product page sends a product with all its colours, photos and stock, saved together
 * (ProductVariations); ProductColorController and StockController change one colour at a time.
 * A product can only be in the shop with a shown colour that has a photo; otherwise it is a draft (or archived).
 * Its web address is made from its name when it is created and then stays, so links keep working after a rename.
 */
final class ProductController extends AdminController
{
    private const LIST_LIMIT = 200;

    public function __construct(
        private readonly Product $products,
        private readonly ProductColor $colors,
        private readonly Variant $variants,
        private readonly SizeChart $charts,
        private readonly Department $departments,
        private readonly Category $categories,
        private readonly ProductVariations $variations,
        private readonly Database $db,
    ) {
    }

    /** GET /v1/admin/products?status=active&q=…: the newest first (at most 200). */
    public function index(Request $request): Response
    {
        $filters = Validator::make($request->allQuery(), [
            'status' => 'nullable|in:' . implode(',', Product::STATUSES),
            'q' => 'nullable|string|max:80',
        ])->validate();

        $items = array_map(static fn (array $p): array => [
            'id' => $p['id'],
            'slug' => $p['slug'],
            'name' => $p['name'],
            'style_no' => $p['style_no'],
            'department' => $p['department_name'],
            'category' => $p['category_name'],
            'price_paisa' => $p['price_paisa'],
            'sale_price_paisa' => $p['sale_price_paisa'],
            'status' => $p['status'],
            'color_count' => $p['color_count'],
            'stock' => $p['stock'],
            'thumbnail' => $p['thumbnail'],
            'created_at' => $p['created_at'],
        ], $this->products->adminList($filters['status'] ?? null, $filters['q'] ?? null, self::LIST_LIMIT));

        return Response::data($items, ['counts' => $this->products->countByStatus(), 'limit' => self::LIST_LIMIT]);
    }

    /** GET /v1/admin/catalog: the size systems, the kinds with their specs, and the departments and categories, for the forms. */
    public function catalog(Request $request): Response
    {
        return Response::data(ProductTypes::describe() + [
            'departments' => array_map(static fn (array $d): array => ['id' => $d['id'], 'slug' => $d['slug'], 'name' => $d['name'], 'size_system' => $d['size_system']], $this->departments->all()),
            'categories' => array_map(static fn (array $c): array => ['id' => $c['id'], 'slug' => $c['slug'], 'name' => $c['name'], 'kind' => $c['kind']], $this->categories->all()),
        ]);
    }

    /** GET /v1/admin/products/{id}: the product with its colours, photos and stock. */
    public function show(Request $request): Response
    {
        return Response::data($this->present($this->id($request)));
    }

    /**
     * POST /v1/admin/products {…, status?: draft|active, colors?: [{name, hex?, is_active?, images, pieces?: {size: number}}], stock_note?}
     * A draft unless `status` is "active". The colours' pieces are recorded as received.
     */
    public function store(Request $request): Response
    {
        [$data, $colors, , $note] = $this->validatedWithColors($request, null, []);
        $data['slug'] = $this->uniqueSlug($data['name']);
        $staffId = $this->staff($request)['id'];

        $id = $this->db->transaction(function () use ($data, $colors, $note, $staffId): int {
            $id = $this->products->create($data);
            if ($colors !== null) {
                $ids = $this->variations->saveColors($id, $colors, []);
                $this->variants->sync($id, $data['sizes']);
                $this->variations->saveStock($colors, $ids, 'received', $note, $staffId);
            }
            $this->checkShopColor($id, $data['status']);

            return $id;
        });

        return Response::data($this->present($id), [], 201);
    }

    /**
     * PUT /v1/admin/products/{id} {…, colors?: [{id?, name, hex?, is_active?, images, pieces?: {size: number}}], stock_reason?, stock_note?}
     * With `colors`, the list is the product's whole list of colours: see ProductVariations. Without it, the colours stay.
     */
    public function update(Request $request): Response
    {
        $id = $this->id($request);
        $before = $this->findOrFail($id);
        $existing = $this->colors->forProducts([$id], false)[$id] ?? [];
        [$data, $colors, $reason, $note] = $this->validatedWithColors($request, $before, $existing);
        $staffId = $this->staff($request)['id'];

        // A size can only go once it has no stock left.
        $left = $this->variants->stockOutside($id, $data['sizes']);
        if ($left !== []) {
            $sizes = array_map(static fn (string $size, int $pieces): string => "{$size} ({$pieces} in stock)", array_keys($left), $left);
            throw new ValidationException(['sizes' => sprintf(
                'Size %s still %s stock. Set %s stock to 0 first.',
                implode(', ', $sizes),
                count($left) === 1 ? 'has' : 'have',
                count($left) === 1 ? 'its' : 'their',
            )]);
        }

        $this->db->transaction(function () use ($id, $data, $colors, $existing, $reason, $note, $staffId): void {
            $this->products->update($id, $data);
            $ids = $colors === null ? [] : $this->variations->saveColors($id, $colors, $existing);
            $this->variants->deleteOutside($id, $data['sizes']);
            $this->variants->sync($id, $data['sizes']);
            if ($colors !== null) {
                $this->variations->saveStock($colors, $ids, $reason, $note, $staffId);
            }
            $this->checkShopColor($id, $data['status']);
        });

        return Response::data($this->present($id));
    }

    /** DELETE /v1/admin/products/{id}: only without stock (otherwise it is archived). */
    public function destroy(Request $request): Response
    {
        $id = $this->id($request);
        $this->findOrFail($id);
        $stock = $this->variants->productStock($id);
        if ($stock > 0) {
            throw new HttpException(409, 'has_stock', sprintf('This product has %d piece%s in stock. Archive it instead, or set its stock to 0 first.', $stock, $stock === 1 ? '' : 's'));
        }
        $this->products->delete($id);

        return Response::noContent();
    }

    /** @return array<string, mixed> */
    private function present(int $id): array
    {
        $product = $this->findOrFail($id);
        $colors = $this->colors->forProducts([$id], false)[$id] ?? [];
        $stock = $this->variants->stockByColor(array_column($colors, 'id'));
        $product['specs'] = ProductTypes::values($product);
        $product['colors'] = array_map(static fn (array $color): array => $color + [
            // Every size of the product, in its order.
            'stock' => array_map(static fn (string $size): array => ['size' => $size, 'stock' => $stock[$color['id']][$size] ?? 0], $product['sizes']),
        ], $colors);
        $product['stock'] = array_sum(array_map('array_sum', $stock));

        return $product;
    }

    /** A product in the shop needs a shown colour with a photo (checked once its colours are saved). */
    private function checkShopColor(int $id, string $status): void
    {
        if ($status === 'active' && ($this->colors->forProducts([$id], true, 1)[$id] ?? []) === []) {
            throw new ValidationException(['status' => 'Add a shown colour with a photo before putting this product in the shop.']);
        }
    }

    /** @return array<string, mixed> */
    private function findOrFail(int $id): array
    {
        return $this->products->find($id) ?? throw HttpException::notFound('This product does not exist.');
    }

    /** "Men's slim jeans" → "men-s-slim-jeans", or "men-s-slim-jeans-2" when another product has it. */
    private function uniqueSlug(string $name): string
    {
        $base = Text::slug($name, 180) ?: 'product';
        $slug = $base;
        for ($n = 2; $this->products->slugExists($slug); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    /**
     * The product's fields and, when sent, its colours with their stock, and the reason and note of the stock changes.
     * Problems with any of them are reported together. A new product's stock is always "received".
     *
     * @param array<string, mixed>|null $before null for a new product
     * @param list<array<string, mixed>> $existing the product's colours now
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>|null, 2: string, 3: ?string}
     */
    private function validatedWithColors(Request $request, ?array $before, array $existing): array
    {
        $input = $request->all();
        $errors = [];
        $data = null;
        try {
            $data = $this->validated($request, $before);
        } catch (ValidationException $e) {
            $errors = $e->fields;
        }
        $stock = Validator::make($input, [
            'stock_reason' => 'nullable|in:' . implode(',', Stock::REASONS),
            'stock_note' => 'nullable|string|max:255',
        ]);
        if (!$stock->passes()) {
            $errors += $stock->errors();
        }
        $colors = null;
        if (array_key_exists('colors', $input)) {
            try {
                $colors = $this->variations->validate($input['colors'], $existing, $data['sizes'] ?? null);
            } catch (ValidationException $e) {
                $errors += $e->fields;
            }
        }
        if ($errors !== [] || $data === null) {
            throw new ValidationException($errors);
        }
        $extra = $stock->validate();

        return [$data, $colors, $before === null ? 'received' : ($extra['stock_reason'] ?? 'received'), $extra['stock_note'] ?? null];
    }

    /**
     * @param array<string, mixed>|null $before
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?array $before): array
    {
        $input = $request->all();
        $data = Validator::make($input, [
            'name' => 'required|string|min:3|max:200',
            'style_no' => 'nullable|string|max:40',
            'department_id' => 'required|int|min:1',
            'category_id' => 'required|int|min:1',
            'specs' => 'nullable|array',
            'description' => 'nullable|string|max:5000',
            'size_system' => 'nullable|in:' . implode(',', array_keys(ProductTypes::SIZE_SYSTEMS)),
            'sizes' => 'required|array|max:30',
            'size_chart_id' => 'nullable|int|min:1',
            'price_paisa' => 'required|int|min:100|max:100000000',
            'sale_price_paisa' => 'nullable|int|min:100|max:100000000',
            'status' => 'nullable|in:' . implode(',', Product::STATUSES),
        ])->validate();
        // On sale while a sale price below the price is set (owner decision 2026-12-02, question 22).
        $data['sale_price_paisa'] ??= null;
        if ($data['sale_price_paisa'] !== null && $data['sale_price_paisa'] >= $data['price_paisa']) {
            throw new ValidationException(['sale_price_paisa' => 'The sale price must be below the price.']);
        }
        $data['style_no'] ??= null;
        $data['size_chart_id'] ??= null;
        $data['description'] ??= '';
        $data['status'] ??= $before['status'] ?? 'draft';
        if ($before === null && $data['status'] === 'archived') {
            throw new ValidationException(['status' => 'A new product is a draft or in the shop.']);
        }

        $department = $this->departments->find($data['department_id']) ?? throw new ValidationException(['department_id' => 'Choose a department from the list.']);
        // The product's specs are those of its category's kind; its sizes those of its department (e.g. boys' length
        // sizes) or of the kind.
        $category = $this->categories->find($data['category_id']) ?? throw new ValidationException(['category_id' => 'Choose a category from the list.']);
        $kind = (string) $category['kind'];
        $systems = ProductTypes::systemsFor($kind, $department['size_system'] ?? null);
        $data['size_system'] ??= $systems[0];
        if (!in_array($data['size_system'], $systems, true)) {
            throw new ValidationException(['size_system' => sprintf('%s %s use %s.', $department['possessive'], mb_strtolower($category['name']), implode(' or ', array_map(self::systemName(...), $systems)))]);
        }
        if ($data['size_chart_id'] !== null) {
            $chart = $this->charts->find($data['size_chart_id']) ?? throw new ValidationException(['size_chart_id' => 'This size chart does not exist.']);
            if ($chart['size_system'] !== $data['size_system']) {
                throw new ValidationException(['size_chart_id' => sprintf('This chart is for %s. Choose a chart for %s.', self::systemName($chart['size_system']), self::systemName($data['size_system']))]);
            }
        }

        $data['sizes'] = self::sizes(self::textList($input['sizes'] ?? [], 'sizes', 30, 20), $data['size_system']);
        unset($data['specs']);

        return $data + self::specs($input['specs'] ?? [], $kind);
    }

    /**
     * The specs of the product's kind: shared ones in their columns, the others in `attributes`.
     * Specs the kind does not show are cleared (e.g. stretch when a product becomes a T-shirt).
     *
     * @return array<string, mixed>
     */
    private static function specs(mixed $input, string $kind): array
    {
        if (!is_array($input)) {
            throw new ValidationException(['specs' => 'Must be a list of details.']);
        }
        $data = array_fill_keys(ProductTypes::COLUMNS, null);
        $attributes = [];
        foreach (ProductTypes::specs($kind) as $field) {
            $value = $input[$field['key']] ?? null;
            if ($value !== null && !is_string($value)) {
                throw new ValidationException(["specs.{$field['key']}" => 'Must be text.']);
            }
            $value = $value === null || trim($value) === '' ? null : trim($value);
            if ($value !== null && mb_strlen($value) > $field['max']) {
                throw new ValidationException(["specs.{$field['key']}" => "Use at most {$field['max']} characters."]);
            }
            // Stretch and fabric weight are a choice: "Choose stretch or non-stretch.", "Choose light, medium or heavy."
            $choices = ProductTypes::CHOICES[$field['key']] ?? null;
            if ($choices !== null && $value !== null) {
                $value = mb_strtolower($value);
                if (!in_array($value, $choices, true)) {
                    $last = array_pop($choices);
                    throw new ValidationException(["specs.{$field['key']}" => sprintf('Choose %s or %s.', implode(', ', $choices), $last)]);
                }
            }
            if (in_array($field['key'], ProductTypes::COLUMNS, true)) {
                $data[$field['key']] = $value;
            } elseif ($value !== null) {
                $attributes[$field['key']] = $value;
            }
        }
        $data['attributes'] = $attributes;

        return $data;
    }

    /**
     * Sizes as the system writes them, in size order (for "other", in the order typed).
     *
     * @param list<string> $sizes
     * @return list<string>
     */
    private static function sizes(array $sizes, string $system): array
    {
        if ($sizes === []) {
            throw new ValidationException(['sizes' => 'Add at least one size.']);
        }
        $clean = [];
        foreach ($sizes as $size) {
            $normal = ProductTypes::normalizeSize($system, $size);
            if ($normal === null) {
                throw new ValidationException(['sizes' => sprintf('“%s” is not one of the %s.', $size, self::systemName($system))]);
            }
            $clean[] = $normal;
        }
        if (count(array_unique(array_map('mb_strtolower', $clean))) !== count($clean)) {
            throw new ValidationException(['sizes' => 'Each size can only be listed once.']);
        }
        $order = ProductTypes::sizesOf($system);
        if ($order !== null) {
            usort($clean, static fn (string $a, string $b): int => array_search($a, $order, true) <=> array_search($b, $order, true));
        }

        return $clean;
    }

    /** "waist sizes", "letter sizes", "other sizes" */
    private static function systemName(string $system): string
    {
        return $system . ' sizes';
    }

    /** @return list<string> Trimmed, non-empty text items. */
    private static function textList(mixed $items, string $field, int $max, int $maxLength): array
    {
        if (!is_array($items) || !array_is_list($items)) {
            throw new ValidationException([$field => 'Must be a list.']);
        }
        $clean = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                throw new ValidationException([$field => 'Must be a list of text.']);
            }
            $text = trim((string) $item);
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > $maxLength) {
                throw new ValidationException([$field => "Each size can be at most {$maxLength} characters."]);
            }
            $clean[] = $text;
        }
        if (count($clean) > $max) {
            throw new ValidationException([$field => "Add at most {$max} sizes."]);
        }

        return $clean;
    }
}
