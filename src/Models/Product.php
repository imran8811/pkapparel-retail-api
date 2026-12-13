<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * Products: one page in the shop each, with colours (ProductColor) and stock per colour and size (Variant).
 * One price for every colour and size (owner decision 2026-12-01). A product is in a department and a category; its
 * specs and sizes are those of its category's kind (ProductTypes), which find() adds to the row as `kind`.
 */
final class Product
{
    /** draft: being prepared · active: in the shop · archived: no longer sold. */
    public const STATUSES = ['draft', 'active', 'archived'];

    /** Columns the admin may write. Specs beyond the shared columns (neckline, sleeve…) are kept in `attributes`. */
    public const FILLABLE = [
        'slug', 'name', 'style_no', 'department_id', 'category_id', 'fit', 'fabric', 'composition', 'fabric_weight', 'stretch',
        'wash', 'closure', 'attributes', 'description', 'size_system', 'sizes', 'size_chart_id', 'price_paisa', 'sale_price_paisa', 'status',
    ];

    /**
     * What the shop shows: products in the shop with at least one active colour that has a photo. (Staff cannot put a
     * product in the shop without one, nor take its last one away; this keeps a broken product out of the shop anyway.)
     */
    public const VISIBLE = "p.status = 'active' AND EXISTS (SELECT 1 FROM product_colors vc JOIN product_images vi ON vi.color_id = vc.id
        WHERE vc.product_id = p.id AND vc.is_active = 1)";

    /** Newest first: by the date added, then by id (for products added in the same second). */
    private const NEWEST = 'p.created_at DESC, p.id DESC';

    private const SELECT = 'SELECT p.*, d.slug AS department, c.slug AS category, c.kind
        FROM products p JOIN departments d ON d.id = p.department_id JOIN categories c ON c.id = p.category_id';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Products the shop shows, newest first.
     *
     * @param array{department_id?: ?int, category_id?: ?int, q?: ?string, exclude?: ?int} $filters
     * @return list<array<string, mixed>>
     */
    public function listing(array $filters, int $limit): array
    {
        $where = [self::VISIBLE];
        $params = [];
        foreach (['department_id' => 'p.department_id', 'category_id' => 'p.category_id'] as $key => $column) {
            if (!empty($filters[$key])) {
                $where[] = "{$column} = ?";
                $params[] = $filters[$key];
            }
        }
        if (isset($filters['ids'])) {
            if ($filters['ids'] === []) {
                return [];
            }
            $where[] = 'p.id IN (' . implode(', ', array_fill(0, count($filters['ids']), '?')) . ')';
            array_push($params, ...array_map('intval', $filters['ids']));
        }
        if (!empty($filters['exclude'])) {
            $where[] = 'p.id <> ?';
            $params[] = $filters['exclude'];
        }
        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = '(p.name LIKE ? OR p.style_no = ? OR c.name LIKE ? OR EXISTS (SELECT 1 FROM product_colors qc
                WHERE qc.product_id = p.id AND qc.is_active = 1 AND qc.name LIKE ?))';
            array_push($params, $like, $search, $like, $like);
        }

        $rows = $this->db->fetchAll(self::SELECT . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . self::NEWEST . ' LIMIT ' . $limit, $params);

        return array_map([self::class, 'decode'], $rows);
    }

    /** @return list<array{department_id: int, category_id: int, count: int}> Products the shop shows, per department and category. */
    public function sectionCounts(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT p.department_id, p.category_id, COUNT(*) AS products FROM products p WHERE ' . self::VISIBLE . ' GROUP BY p.department_id, p.category_id'
        );

        return array_map(static fn (array $row): array => [
            'department_id' => (int) $row['department_id'],
            'category_id' => (int) $row['category_id'],
            'count' => (int) $row['products'],
        ], $rows);
    }

    /** @return array<string, mixed>|null A product the shop shows. */
    public function findVisibleBySlug(string $slug): ?array
    {
        $row = $this->db->fetch(self::SELECT . ' WHERE p.slug = ? AND ' . self::VISIBLE, [$slug]);

        return $row === null ? null : self::decode($row);
    }

    // ----- Admin -----

    /**
     * Newest first, with the number of colours, the pieces in stock and the first photo.
     *
     * @return list<array<string, mixed>>
     */
    public function adminList(?string $status, ?string $search, int $limit): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($status !== null) {
            $where[] = 'p.status = ?';
            $params[] = $status;
        }
        if ($search !== null && $search !== '') {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $where[] = '(p.name LIKE ? OR p.style_no LIKE ? OR EXISTS (SELECT 1 FROM product_colors qc WHERE qc.product_id = p.id AND qc.name LIKE ?))';
            array_push($params, $like, $like, $like);
        }

        $rows = $this->db->fetchAll(
            'SELECT p.*, d.name AS department_name, c.name AS category_name,
                (SELECT COUNT(*) FROM product_colors pc WHERE pc.product_id = p.id) AS color_count,
                (SELECT COALESCE(SUM(v.stock), 0) FROM variants v WHERE v.product_id = p.id) AS stock,
                (SELECT i.path FROM product_images i JOIN product_colors ic ON ic.id = i.color_id
                 WHERE i.product_id = p.id ORDER BY ic.sort_order, ic.id, i.sort_order, i.id LIMIT 1) AS thumbnail
             FROM products p JOIN departments d ON d.id = p.department_id JOIN categories c ON c.id = p.category_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . self::NEWEST . ' LIMIT ' . $limit,
            $params,
        );

        return array_map([self::class, 'decode'], $rows);
    }

    /** @return array<string, int> Products per status. */
    public function countByStatus(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS total FROM products GROUP BY status') as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /** @return array<string, mixed>|null Any product, whatever its status. */
    public function find(int $id): ?array
    {
        $row = $this->db->fetch(self::SELECT . ' WHERE p.id = ?', [$id]);

        return $row === null ? null : self::decode($row);
    }

    /** @return array{id: int, slug: string, name: string, status: string}|null Any product (in the shop or not). */
    public function findBySlug(string $slug): ?array
    {
        $row = $this->db->fetch('SELECT id, slug, name, status FROM products WHERE slug = ?', [$slug]);

        return $row === null ? null : ['id' => (int) $row['id'], 'slug' => (string) $row['slug'], 'name' => (string) $row['name'], 'status' => (string) $row['status']];
    }

    public function slugExists(string $slug): bool
    {
        return $this->db->fetchValue('SELECT id FROM products WHERE slug = ?', [$slug]) !== null;
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): int
    {
        return $this->db->insert('products', self::encode($data));
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        $fields = self::encode($data);
        if ($fields !== []) {
            $this->db->update('products', $fields, ['id' => $id]);
        }
    }


    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM products WHERE id = ?', [$id]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function encode(array $data): array
    {
        $fields = array_intersect_key($data, array_flip(self::FILLABLE));
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        if (array_key_exists('sizes', $fields)) {
            $fields['sizes'] = json_encode(array_values($fields['sizes']), $flags);
        }
        if (array_key_exists('attributes', $fields)) {
            $fields['attributes'] = ($fields['attributes'] ?? []) === [] ? null : json_encode($fields['attributes'], $flags);
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array
    {
        $row['sizes'] = json_decode((string) $row['sizes'], true) ?: [];
        $attributes = json_decode((string) ($row['attributes'] ?? ''), true);
        $row['attributes'] = is_array($attributes) ? $attributes : [];
        foreach (['id', 'department_id', 'category_id', 'size_chart_id', 'price_paisa', 'sale_price_paisa', 'color_count', 'stock'] as $column) {
            if (isset($row[$column])) {
                $row[$column] = (int) $row[$column];
            }
        }
        foreach (['created_at', 'updated_at'] as $column) {
            $row[$column] = gmdate(DATE_ATOM, (int) strtotime($row[$column] . ' UTC'));
        }

        return $row;
    }
}
