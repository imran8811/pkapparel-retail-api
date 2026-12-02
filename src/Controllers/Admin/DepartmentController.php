<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\ValidationException;
use App\Models\Department;

/**
 * /v1/admin/departments: Men, Women… A department's page is /{slug}. Its name in titles (`possessive`, "Men's") is
 * made from the name unless staff type one ("Kids'" for Kids).
 */
final class DepartmentController extends SectionController
{
    public function __construct(Department $departments)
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
        return ['possessive' => 'nullable|string|max:' . Department::NAME_MAX];
    }

    protected function prepare(array $data, ?array $before): array
    {
        $data['possessive'] = ($data['possessive'] ?? null) ?: Department::possessive($data['name']);

        return $data;
    }

    protected function checkSlug(string $slug): void
    {
        if (in_array($slug, Department::RESERVED, true)) {
            throw new ValidationException(['name' => "“{$slug}” is one of the website's own addresses. Choose another name."]);
        }
    }
}
