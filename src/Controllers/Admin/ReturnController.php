<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\ReturnRequest;
use App\Services\Returns;

/** Returns for staff: the queue, and each return's next step. */
final class ReturnController extends AdminController
{
    public function __construct(private readonly ReturnRequest $returns, private readonly Returns $service)
    {
    }

    /** GET /v1/admin/returns?status=requested: newest first. */
    public function index(Request $request): Response
    {
        $status = Validator::make($request->allQuery(), ['status' => 'nullable|in:' . implode(',', ReturnRequest::STATUSES)])->validate()['status'] ?? null;

        return Response::data($this->returns->adminList($status, 200), ['counts' => $this->returns->countByStatus()]);
    }

    /** POST /v1/admin/returns/{id}/{action}: approve {note?} · reject {note} · receive · refund {refund_paisa, reference?} */
    public function update(Request $request): Response
    {
        $this->service->update($this->id($request), (string) $request->param('action'), $request->all(), $this->staff($request)['id']);

        return Response::noContent();
    }
}
