<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Jeans pants, T-shirts… A category's page in a department is /{department}/{slug}. Its products have the specs and
 * sizes of its `kind` (ProductTypes::KINDS).
 */
final class Category extends Section
{
    public const SLUG_MAX = 40;

    protected const TABLE = 'categories';

    protected const FILLABLE = ['slug', 'name', 'kind', 'sort_order'];

    protected const PRODUCT_COLUMN = 'category_id';

    /** @return array<string, int> The category's products per size system, e.g. {"waist": 3}. */
    public function sizeSystemsUsed(int $id): array
    {
        $rows = $this->db->fetchAll('SELECT size_system, COUNT(*) AS products FROM products WHERE category_id = ? GROUP BY size_system', [$id]);

        return array_map('intval', array_column($rows, 'products', 'size_system'));
    }
}
