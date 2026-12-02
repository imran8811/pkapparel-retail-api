<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\ValidationException;
use App\Models\Category;
use App\Models\ProductTypes;

/**
 * /v1/admin/categories: Jeans pants, T-shirts… Its products have the specs and sizes of its `kind`. The kind can change
 * while no product uses sizes the new kind doesn't have; specs the new kind lacks are no longer shown.
 */
final class CategoryController extends SectionController
{
    public function __construct(private readonly Category $categories)
    {
        parent::__construct($categories);
    }

    protected function label(): string
    {
        return 'category';
    }

    protected function slugMax(): int
    {
        return Category::SLUG_MAX;
    }

    protected function rules(): array
    {
        return ['kind' => 'required|in:' . implode(',', ProductTypes::kinds())];
    }

    protected function prepare(array $data, ?array $before): array
    {
        if ($before === null || $data['kind'] === $before['kind']) {
            return $data;
        }
        // Products keep their sizes, so the new kind must have their size systems.
        $unknown = array_diff_key($this->categories->sizeSystemsUsed($before['id']), array_flip(ProductTypes::sizeSystems($data['kind'])));
        if ($unknown !== []) {
            $products = array_sum($unknown);
            throw new ValidationException(['kind' => sprintf(
                '%d product%s of %s use%s %s sizes, which %s don\'t have. Change %s sizes first.',
                $products,
                $products === 1 ? '' : 's',
                $before['name'],
                $products === 1 ? 's' : '',
                implode(' and ', array_keys($unknown)),
                ProductTypes::label($data['kind']),
                $products === 1 ? 'its' : 'their',
            )]);
        }

        return $data;
    }
}
