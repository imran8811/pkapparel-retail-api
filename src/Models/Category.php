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

    /**
     * The category's products per size system, e.g. {"waist": 3}, leaving out those that use their department's own
     * sizes (e.g. boys' length sizes), which do not depend on the category's kind.
     *
     * @return array<string, int>
     */
    public function sizeSystemsUsed(int $id): array
    {
        $rows = $this->db->fetchAll(
            'SELECT p.size_system, COUNT(*) AS products FROM products p JOIN departments d ON d.id = p.department_id
             WHERE p.category_id = ? AND NOT (p.size_system <=> d.size_system) GROUP BY p.size_system',
            [$id],
        );

        return array_map('intval', array_column($rows, 'products', 'size_system'));
    }
}
