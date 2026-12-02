<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * A product's stock per colour and size: one row (a variant) for each colour and each of the product's sizes, made
 * when either is added. Only App\Services\Stock changes `stock`, recording each change.
 */
final class Variant
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param list<int> $colorIds
     * @return array<int, array<string, int>> colour id => [size => pieces in stock]
     */
    public function stockByColor(array $colorIds): array
    {
        if ($colorIds === []) {
            return [];
        }
        $in = implode(', ', array_fill(0, count($colorIds), '?'));
        $stock = [];
        foreach ($this->db->fetchAll("SELECT color_id, size, stock FROM variants WHERE color_id IN ({$in})", $colorIds) as $row) {
            $stock[(int) $row['color_id']][(string) $row['size']] = (int) $row['stock'];
        }

        return $stock;
    }

    /**
     * Gives every colour of the product a variant for each of its sizes (new ones start with no stock), and writes the
     * sizes as the product does: the collation ignores letter case, so "One size" is the same variant as "One Size".
     *
     * @param list<string> $sizes
     */
    public function sync(int $productId, array $sizes): void
    {
        foreach ($sizes as $size) {
            $this->db->execute('UPDATE variants SET size = ? WHERE product_id = ? AND size = ?', [$size, $productId, $size]);
        }
        foreach ($this->db->fetchAll('SELECT id FROM product_colors WHERE product_id = ?', [$productId]) as $color) {
            foreach ($sizes as $size) {
                $this->db->execute(
                    'INSERT INTO variants (product_id, color_id, size) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE product_id = product_id',
                    [$productId, (int) $color['id'], $size],
                );
            }
        }
    }

    /**
     * Pieces in stock of the sizes a product would no longer have.
     *
     * @param list<string> $sizes the product's sizes
     * @return array<string, int> size => pieces (only sizes with stock)
     */
    public function stockOutside(int $productId, array $sizes): array
    {
        [$notIn, $params] = self::notIn($sizes);
        $rows = $this->db->fetchAll(
            "SELECT size, SUM(stock) AS pieces FROM variants WHERE product_id = ? AND stock > 0{$notIn} GROUP BY size ORDER BY size",
            [$productId, ...$params],
        );

        return array_map('intval', array_column($rows, 'pieces', 'size'));
    }

    /** @param list<string> $sizes the product's sizes: variants of other sizes are removed (they have no stock). */
    public function deleteOutside(int $productId, array $sizes): void
    {
        [$notIn, $params] = self::notIn($sizes);
        $this->db->execute("DELETE FROM variants WHERE product_id = ?{$notIn}", [$productId, ...$params]);
    }

    public function colorStock(int $colorId): int
    {
        return (int) $this->db->fetchValue('SELECT COALESCE(SUM(stock), 0) FROM variants WHERE color_id = ?', [$colorId]);
    }

    public function productStock(int $productId): int
    {
        return (int) $this->db->fetchValue('SELECT COALESCE(SUM(stock), 0) FROM variants WHERE product_id = ?', [$productId]);
    }

    /**
     * @param list<string> $sizes
     * @return array{0: string, 1: list<string>}
     */
    private static function notIn(array $sizes): array
    {
        return $sizes === [] ? ['', []] : [' AND size NOT IN (' . implode(', ', array_fill(0, count($sizes), '?')) . ')', $sizes];
    }
}
