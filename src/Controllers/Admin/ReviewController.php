<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\Review;

/** Reviews for staff (owner decision 2026-12-02: shown at once; staff can hide them). */
final class ReviewController extends AdminController
{
    public function __construct(private readonly Review $reviews)
    {
    }

    /** GET /v1/admin/reviews?status=visible: newest first (at most 200). */
    public function index(Request $request): Response
    {
        $status = Validator::make($request->allQuery(), ['status' => 'nullable|in:' . implode(',', Review::STATUSES)])->validate()['status'] ?? null;

        return Response::data($this->reviews->adminList($status, 200), ['counts' => $this->reviews->countByStatus(), 'limit' => 200]);
    }

    /** PUT /v1/admin/reviews/{id} {status: visible|hidden} */
    public function update(Request $request): Response
    {
        $id = $this->id($request);
        $this->reviews->find($id) ?? throw HttpException::notFound('This review does not exist.');
        $status = Validator::make($request->all(), ['status' => 'required|in:' . implode(',', Review::STATUSES)])->validate()['status'];
        $this->reviews->setStatus($id, $status);

        return Response::noContent();
    }
}
