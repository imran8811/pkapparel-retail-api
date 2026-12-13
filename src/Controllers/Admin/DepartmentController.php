<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\ValidationException;
use App\Models\Department;
use App\Models\ProductTypes;

/**
 * /v1/admin/departments: Men, Women, Boys… A department's page is /{slug}. Its name in titles (`possessive`, "Men's")
 * is made from the name unless staff type one ("Kids'" for Kids). `size_system` gives its products sizes of their own
 * (Boys: length); left out of a request, it stays as it is.
 */
final class DepartmentController extends SectionController
{
    public function __construct(private readonly Department $departments)
    {
        parent::__construct($departments);
    }

    protected function label(): string
    {
        return 'department';
    }

    protected function slugMax(): int
    {
        return Department::SLUG_MAX;
    }

    protected function rules(): array
    {
        return [
            'possessive' => 'nullable|string|max:' . Department::NAME_MAX,
            'size_system' => 'nullable|in:' . implode(',', ProductTypes::departmentSystems()),
        ];
    }

    protected function prepare(array $data, ?array $before): array
    {
        $data['possessive'] = ($data['possessive'] ?? null) ?: Department::possessive($data['name']);
        $old = $before['size_system'] ?? null;
        if ($before !== null && $old !== null && array_key_exists('size_system', $data) && $data['size_system'] !== $old) {
            $products = $this->departments->productsRelyingOn($before['id'], $old);
            if ($products > 0) {
                throw new ValidationException(['size_system' => sprintf(
                    '%d product%s of %s use%s %s sizes, which %s category does not have. Change %s sizes first.',
                    $products,
                    $products === 1 ? '' : 's',
                    $before['name'],
                    $products === 1 ? 's' : '',
                    $old,
                    $products === 1 ? 'its' : 'their',
                    $products === 1 ? 'its' : 'their',
                )]);
            }
        }

        return $data;
    }

    protected function checkSlug(string $slug): void
    {
        if (in_array($slug, Department::RESERVED, true)) {
            throw new ValidationException(['name' => "“{$slug}” is one of the website's own addresses. Choose another name."]);
        }
    }
}
