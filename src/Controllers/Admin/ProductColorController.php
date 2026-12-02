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
use App\Models\Product;
use App\Models\ProductColor;
use App\Models\Variant;
use App\Services\ImageStore;

/**
 * The colours of a product, with their photos. A new colour gets a variant for each of the product's sizes, with no
 * stock. A colour with stock cannot be deleted (it can be hidden), and a product in the shop keeps at least one shown
 * colour with a photo.
 */
final class ProductColorController extends AdminController
{
    public function __construct(
        private readonly Product $products,
        private readonly ProductColor $colors,
        private readonly Variant $variants,
        private readonly ImageStore $images,
        private readonly Database $db,
    ) {
    }

    /** POST /v1/admin/products/{id}/colors {name, hex?, is_active?, sort_order?, images: [{path, alt}]} */
    public function store(Request $request): Response
    {
        $product = $this->products->find($this->id($request)) ?? throw HttpException::notFound('This product does not exist.');
        [$data, $photos] = $this->validated($request, $product['id'], null);
        $data['sort_order'] ??= $this->colors->nextSortOrder($product['id']);

        $id = $this->db->transaction(function () use ($product, $data, $photos): int {
            $id = $this->colors->create($product['id'], $data, $photos ?? []);
            $this->variants->sync($product['id'], $product['sizes']);

            return $id;
        });

        return Response::data($this->colors->find($id), [], 201);
    }

    /** PUT /v1/admin/product-colors/{id} */
    public function update(Request $request): Response
    {
        [$color, $product] = $this->colorAndProduct($request);
        [$data, $photos] = $this->validated($request, $product['id'], $color['id']);
        if (!isset($data['sort_order'])) {
            unset($data['sort_order']);
        }
        $this->guardShopColor($product, $color, $data['is_active'], $photos);

        $this->db->transaction(fn () => $this->colors->update($color['id'], $product['id'], $data, $photos));

        return Response::data($this->colors->find($color['id']));
    }

    /** DELETE /v1/admin/product-colors/{id} */
    public function destroy(Request $request): Response
    {
        [$color, $product] = $this->colorAndProduct($request);
        $stock = $this->variants->colorStock($color['id']);
        if ($stock > 0) {
            throw new HttpException(409, 'has_stock', sprintf('%s has %d piece%s in stock. Hide the colour instead, or set its stock to 0 first.', $color['name'], $stock, $stock === 1 ? '' : 's'));
        }
        $this->guardShopColor($product, $color, false, []);

        $this->colors->delete($color['id']);

        return Response::noContent();
    }

    /**
     * A product in the shop must keep at least one shown colour with a photo.
     *
     * @param array<string, mixed> $product
     * @param array<string, mixed> $color
     * @param list<array<string, mixed>>|null $photos the colour's new photos (null: unchanged)
     */
    private function guardShopColor(array $product, array $color, bool $staysActive, ?array $photos): void
    {
        if ($product['status'] !== 'active' || ($staysActive && ($photos === null || $photos !== []))) {
            return;
        }
        foreach ($this->colors->forProducts([$product['id']], true, 1)[$product['id']] ?? [] as $other) {
            if ($other['id'] !== $color['id']) {
                return;
            }
        }
        throw new ValidationException(['color' => 'This product is in the shop and needs at least one shown colour with a photo. Add another colour first, or take the product out of the shop.']);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function colorAndProduct(Request $request): array
    {
        $color = $this->colors->find($this->id($request)) ?? throw HttpException::notFound('This colour does not exist.');
        $product = $this->products->find($color['product_id']) ?? throw HttpException::notFound('This product does not exist.');

        return [$color, $product];
    }

    /** @return array{0: array<string, mixed>, 1: list<array{path: string, alt: string, width: int, height: int}>|null} */
    private function validated(Request $request, int $productId, ?int $colorId): array
    {
        $input = $request->all();
        $data = Validator::make($input, ProductColor::RULES)->validate();
        $data['slug'] = $this->uniqueSlug($productId, $data['name'], $colorId);
        $data['hex'] = isset($data['hex']) ? strtolower($data['hex']) : null;
        $data['is_active'] ??= true;
        $photos = array_key_exists('images', $input) ? $this->images->photos($input['images'], ProductColor::MAX_PHOTOS) : null;

        return [$data, $photos];
    }

    private function uniqueSlug(int $productId, string $name, ?int $colorId): string
    {
        $base = Text::slug($name, 70) ?: 'colour';
        $slug = $base;
        for ($n = 2; $this->colors->slugExists($productId, $slug, $colorId); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }
}
