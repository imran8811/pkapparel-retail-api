<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use App\Core\Text;

/** The colours of a product, each with its photos. The shop shows active colours that have a photo. */
final class ProductColor
{
    public const MAX_PHOTOS = 12;

    public const RULES = [
        'name' => 'required|string|max:80',
        'hex' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        'is_active' => 'nullable|bool',
        'sort_order' => 'nullable|int|min:0|max:1000000',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Colours of the given products with their photos, in display order.
     *
     * @param list<int> $productIds
     * @param bool $shopOnly only what the shop shows: active colours with at least one photo
     * @return array<int, list<array<string, mixed>>> product id => colours
     */
    public function forProducts(array $productIds, bool $shopOnly, int $imagesPerColor = 0): array
    {
        if ($productIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($productIds), '?'));
        $colors = $this->db->fetchAll(
            "SELECT * FROM product_colors WHERE product_id IN ({$in})" . ($shopOnly ? ' AND is_active = 1' : '') . ' ORDER BY sort_order, id',
            $productIds,
        );
        $images = $this->db->fetchAll(
            "SELECT color_id, path, alt, width, height FROM product_images WHERE product_id IN ({$in}) ORDER BY sort_order, id",
            $productIds,
        );

        $byColor = [];
        foreach ($images as $image) {
            $colorId = (int) $image['color_id'];
            if ($imagesPerColor > 0 && count($byColor[$colorId] ?? []) >= $imagesPerColor) {
                continue;
            }
            $byColor[$colorId][] = [
                'path' => (string) $image['path'],
                'alt' => (string) $image['alt'],
                'width' => (int) $image['width'],
                'height' => (int) $image['height'],
            ];
        }

        $result = [];
        foreach ($colors as $color) {
            $photos = $byColor[(int) $color['id']] ?? [];
            if ($shopOnly && $photos === []) {
                continue;
            }
            $result[(int) $color['product_id']][] = self::present($color) + ['images' => $photos];
        }

        return $result;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->db->fetch('SELECT * FROM product_colors WHERE id = ?', [$id]);

        return $row === null ? null : self::present($row);
    }

    public function slugExists(int $productId, string $slug, ?int $exceptId = null): bool
    {
        return $this->db->fetchValue(
            'SELECT id FROM product_colors WHERE product_id = ? AND slug = ? AND id <> ?',
            [$productId, $slug, $exceptId ?? 0],
        ) !== null;
    }

    /** "Mid blue" → "mid-blue", or "mid-blue-2" when another colour of the product has it. */
    public function uniqueSlug(int $productId, string $name, ?int $exceptId = null): string
    {
        $base = Text::slug($name, 70) ?: 'colour';
        $slug = $base;
        for ($n = 2; $this->slugExists($productId, $slug, $exceptId); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    public function nextSortOrder(int $productId): int
    {
        return (int) $this->db->fetchValue('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM product_colors WHERE product_id = ?', [$productId]);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<array{path: string, alt: string, width: int, height: int}> $images
     */
    public function create(int $productId, array $data, array $images): int
    {
        $id = $this->db->insert('product_colors', ['product_id' => $productId] + self::encode($data));
        $this->replaceImages($productId, $id, $images);

        return $id;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<array{path: string, alt: string, width: int, height: int}>|null $images null keeps the current photos
     */
    public function update(int $id, int $productId, array $data, ?array $images): void
    {
        $fields = self::encode($data);
        if ($fields !== []) {
            $this->db->update('product_colors', $fields, ['id' => $id]);
        }
        if ($images !== null) {
            $this->replaceImages($productId, $id, $images);
        }
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM product_colors WHERE id = ?', [$id]);
    }

    /** @param list<array{path: string, alt: string, width: int, height: int}> $images */
    private function replaceImages(int $productId, int $colorId, array $images): void
    {
        $this->db->execute('DELETE FROM product_images WHERE color_id = ?', [$colorId]);
        foreach (array_values($images) as $index => $image) {
            $this->db->insert('product_images', [
                'product_id' => $productId,
                'color_id' => $colorId,
                'path' => $image['path'],
                'alt' => $image['alt'],
                'width' => $image['width'],
                'height' => $image['height'],
                'sort_order' => ($index + 1) * 10,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function encode(array $data): array
    {
        $fields = array_intersect_key($data, array_flip(['name', 'slug', 'hex', 'is_active', 'sort_order']));
        if (array_key_exists('is_active', $fields)) {
            $fields['is_active'] = $fields['is_active'] ? 1 : 0;
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, product_id: int, name: string, slug: string, hex: ?string, is_active: bool, sort_order: int}
     */
    private static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'product_id' => (int) $row['product_id'],
            'name' => (string) $row['name'],
            'slug' => (string) $row['slug'],
            'hex' => $row['hex'],
            'is_active' => (bool) $row['is_active'],
            'sort_order' => (int) $row['sort_order'],
        ];
    }
}
