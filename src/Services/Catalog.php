<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Category;
use App\Models\Department;
use App\Models\Product;
use App\Models\ProductColor;
use App\Models\ProductTypes;
use App\Models\Review;
use App\Models\SizeChart;
use App\Models\Variant;

/**
 * What the shop shows: its departments and categories, product cards for lists and full product pages with their
 * reviews. Only colours with a photo are shown, and only whether a size is in stock, never how many pieces. Prices are
 * what customers pay (the sale price while a product is on sale, with the regular price in `was_paisa`).
 */
final class Catalog
{
    /** The most products one list returns (a department page filters them in the browser). */
    public const MAX_LIST = 500;

    private const RELATED = 4;

    /** The newest reviews a product page shows. */
    private const REVIEWS = 20;

    public function __construct(
        private readonly Product $products,
        private readonly ProductColor $colors,
        private readonly Variant $variants,
        private readonly SizeChart $charts,
        private readonly Department $departments,
        private readonly Category $categories,
        private readonly Review $reviews,
    ) {
    }

    /**
     * The departments in staff order, each with the categories (in staff order) that have products in it, and how
     * many products the shop shows in each.
     *
     * @return array{departments: list<array<string, mixed>>}
     */
    public function sections(): array
    {
        $counts = [];
        foreach ($this->products->sectionCounts() as $row) {
            $counts[$row['department_id']][$row['category_id']] = $row['count'];
        }
        $categories = $this->categories->all();

        return ['departments' => array_map(static fn (array $department): array => [
            'slug' => $department['slug'],
            'name' => $department['name'],
            'possessive' => $department['possessive'],
            'product_count' => array_sum($counts[$department['id']] ?? []),
            'categories' => array_values(array_map(static fn (array $category): array => [
                'slug' => $category['slug'],
                'name' => $category['name'],
                'product_count' => $counts[$department['id']][$category['id']],
            ], array_filter($categories, static fn (array $category): bool => isset($counts[$department['id']][$category['id']])))),
        ], $this->departments->all())];
    }

    /**
     * Product cards, newest first. Unknown department or category slugs give an empty list.
     *
     * @param array{department?: ?string, category?: ?string, q?: ?string} $filters
     * @return list<array<string, mixed>>
     */
    public function listing(array $filters, int $limit): array
    {
        $where = ['q' => $filters['q'] ?? null];
        foreach (['department' => $this->departments, 'category' => $this->categories] as $key => $sections) {
            if (!empty($filters[$key])) {
                $section = $sections->findBySlug((string) $filters[$key]);
                if ($section === null) {
                    return [];
                }
                $where["{$key}_id"] = $section['id'];
            }
        }

        return $this->cards($this->products->listing($where, $limit));
    }

    /**
     * Cards of these products that the shop shows, in the order given (e.g. a wishlist).
     *
     * @param list<int> $productIds
     * @return list<array<string, mixed>>
     */
    public function cardsFor(array $productIds): array
    {
        $products = $this->products->listing(['ids' => $productIds], max(1, count($productIds)));
        $position = array_flip($productIds);
        usort($products, static fn (array $a, array $b): int => $position[$a['id']] <=> $position[$b['id']]);

        return $this->cards($products);
    }

    /** @return array<string, mixed>|null The full product page, or null when the shop does not show the product. */
    public function product(string $slug): ?array
    {
        $product = $this->products->findVisibleBySlug($slug);
        $colors = $product === null ? [] : $this->colors->forProducts([$product['id']], true)[$product['id']] ?? [];
        if ($product === null || $colors === []) {
            return null;
        }
        $stock = $this->variants->stockByColor(array_column($colors, 'id'));
        $chart = $product['size_chart_id'] !== null ? $this->charts->find($product['size_chart_id']) : null;
        $department = $this->departments->find($product['department_id']);
        $category = $this->categories->find($product['category_id']);

        $values = ProductTypes::values($product);
        $specs = [];
        foreach (ProductTypes::specs((string) $product['kind']) as $field) {
            if ($values[$field['key']] !== null) {
                $specs[] = ['key' => $field['key'], 'label' => $field['label'], 'value' => $values[$field['key']]];
            }
        }

        $shopColors = array_map(static fn (array $color): array => [
            'name' => $color['name'],
            'slug' => $color['slug'],
            'hex' => $color['hex'],
            'images' => $color['images'],
            // Every size of the product, in its order: whether this colour has it in stock.
            'sizes' => array_map(static fn (string $size): array => [
                'size' => $size,
                'in_stock' => ($stock[$color['id']][$size] ?? 0) > 0,
            ], $product['sizes']),
        ], $colors);

        return [
            'slug' => $product['slug'],
            'name' => $product['name'],
            'department' => ['slug' => $department['slug'] ?? '', 'name' => $department['name'] ?? '', 'possessive' => $department['possessive'] ?? ''],
            'category' => ['slug' => $category['slug'] ?? '', 'name' => $category['name'] ?? ''],
        ] + self::prices($product) + [
            'rating' => $this->reviews->ratings([$product['id']])[$product['id']] ?? null,
            'reviews' => $this->reviews->forProduct($product['id'], self::REVIEWS),
            'description' => $product['description'],
            'specs' => $specs,
            'size_system' => $product['size_system'],
            'sizes' => $product['sizes'],
            'size_chart' => $chart === null ? null : [
                'name' => $chart['name'],
                'unit' => $chart['unit'],
                'measurements' => $chart['measurements'],
                'rows' => $chart['size_rows'],
                'note' => $chart['note'],
            ],
            'colors' => $shopColors,
            'sold_out' => !self::anyInStock($shopColors),
            'updated_at' => $product['updated_at'],
            'related' => $this->related($product),
        ];
    }

    /**
     * Cards for a list: the product's first two photos of each colour, its sizes and those in stock in any colour.
     *
     * @param list<array<string, mixed>> $products
     * @return list<array<string, mixed>>
     */
    private function cards(array $products): array
    {
        $colors = $this->colors->forProducts(array_map(static fn (array $p): int => $p['id'], $products), true, 2);
        $colorIds = [];
        foreach ($colors as $list) {
            array_push($colorIds, ...array_column($list, 'id'));
        }
        $stock = $this->variants->stockByColor($colorIds);
        $ratings = $this->reviews->ratings(array_map(static fn (array $p): int => $p['id'], $products));

        $cards = [];
        foreach ($products as $product) {
            $productColors = $colors[$product['id']] ?? [];
            if ($productColors === []) {
                continue;
            }
            $inStock = array_values(array_filter($product['sizes'], static function (string $size) use ($productColors, $stock): bool {
                foreach ($productColors as $color) {
                    if (($stock[$color['id']][$size] ?? 0) > 0) {
                        return true;
                    }
                }

                return false;
            }));
            $cards[] = [
                'slug' => $product['slug'],
                'name' => $product['name'],
                'department' => $product['department'],
                'category' => $product['category'],
            ] + self::prices($product) + [
                'rating' => $ratings[$product['id']] ?? null,
                'fit' => $product['fit'],
                'sizes' => $product['sizes'],
                'sizes_in_stock' => $inStock,
                'sold_out' => $inStock === [],
                'colors' => array_map(static fn (array $color): array => [
                    'name' => $color['name'],
                    'slug' => $color['slug'],
                    'hex' => $color['hex'],
                    'image' => $color['images'][0],
                    'hover_image' => $color['images'][1] ?? null,
                ], $productColors),
            ];
        }

        return $cards;
    }

    /**
     * Up to 4 other products: the same category in the same department first, then the rest of the department.
     *
     * @param array<string, mixed> $product
     * @return list<array<string, mixed>>
     */
    private function related(array $product): array
    {
        $same = $this->products->listing(['department_id' => $product['department_id'], 'category_id' => $product['category_id'], 'exclude' => $product['id']], self::RELATED);
        if (count($same) < self::RELATED) {
            $seen = array_column($same, 'id');
            foreach ($this->products->listing(['department_id' => $product['department_id'], 'exclude' => $product['id']], self::RELATED * 2) as $other) {
                if (count($same) >= self::RELATED) {
                    break;
                }
                if (!in_array($other['id'], $seen, true)) {
                    $same[] = $other;
                }
            }
        }

        return $this->cards($same);
    }

    /**
     * @param array<string, mixed> $product
     * @return array{price_paisa: int, was_paisa: ?int} what customers pay, and the regular price while on sale
     */
    private static function prices(array $product): array
    {
        $sale = $product['sale_price_paisa'] ?? null;

        return $sale === null
            ? ['price_paisa' => (int) $product['price_paisa'], 'was_paisa' => null]
            : ['price_paisa' => (int) $sale, 'was_paisa' => (int) $product['price_paisa']];
    }

    /** @param list<array{sizes: list<array{in_stock: bool}>}> $colors */
    private static function anyInStock(array $colors): bool
    {
        foreach ($colors as $color) {
            foreach ($color['sizes'] as $size) {
                if ($size['in_stock']) {
                    return true;
                }
            }
        }

        return false;
    }
}
