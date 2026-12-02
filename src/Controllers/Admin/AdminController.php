<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;

/** Shared helpers for admin controllers (routes behind RequireStaff). */
abstract class AdminController
{
    /** @return array{id: int, name: string, email: string} The logged-in staff member. */
    protected function staff(Request $request): array
    {
        $staff = $request->attribute('staff');
        if (!is_array($staff)) {
            throw HttpException::unauthorized();
        }

        return $staff;
    }

    protected function id(Request $request): int
    {
        $id = (int) $request->param('id');
        if ($id <= 0) {
            throw HttpException::notFound();
        }

        return $id;
    }
}
