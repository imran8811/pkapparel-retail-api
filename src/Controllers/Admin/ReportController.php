<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\Reports;

/** GET /v1/admin/reports?days=30: sales, best sellers, cities and low stock over the last 7, 30 or 90 days. */
final class ReportController extends AdminController
{
    public function __construct(private readonly Reports $reports)
    {
    }

    public function show(Request $request): Response
    {
        $days = Validator::make($request->allQuery(), ['days' => 'nullable|in:7,30,90'])->validate()['days'] ?? '30';

        return Response::data($this->reports->report((int) $days));
    }
}
