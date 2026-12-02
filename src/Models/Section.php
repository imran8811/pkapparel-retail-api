<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Departments and categories, kept by staff under Admin → Categories. A product has one of each. Slugs are part of the
 * shop's addresses (/men, /men/jeans-pants), so they never change once made; names can.
 */
abstract class Section extends Repository
{
    /** The column of `products` that holds its id. */
    protected const PRODUCT_COLUMN = '';

    public const NAME_MAX = 60;

    /** @return list<array<string, mixed>> Every one in staff order, with its number of products (any status) as `products`. */
    public function withCounts(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT t.*, (SELECT COUNT(*) FROM products p WHERE p.' . static::PRODUCT_COLUMN . ' = t.id) AS products
             FROM ' . $this->table() . ' t ORDER BY t.sort_order, t.id',
        );

        return array_map(static function (array $row): array {
            $row = static::cast($row);
            $row['products'] = (int) $row['products'];

            return $row;
        }, $rows);
    }

    /** @return array<string, mixed>|null */
    public function findBySlug(string $slug): ?array
    {
        $row = $this->db->fetch('SELECT * FROM ' . $this->table() . ' WHERE slug = ?', [$slug]);

        return $row === null ? null : static::cast($row);
    }

    public function slugExists(string $slug): bool
    {
        return $this->db->fetchValue('SELECT id FROM ' . $this->table() . ' WHERE slug = ?', [$slug]) !== null;
    }

    /** Whether another one has this name (in any letter case). */
    public function nameExists(string $name, ?int $exceptId = null): bool
    {
        return $this->db->fetchValue('SELECT id FROM ' . $this->table() . ' WHERE LOWER(name) = LOWER(?) AND id <> ?', [$name, $exceptId ?? 0]) !== null;
    }

    /** Products in it, whatever their status. */
    public function productCount(int $id): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM products WHERE ' . static::PRODUCT_COLUMN . ' = ?', [$id]);
    }
}
