<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\Customer;
use App\Services\TokenService;

/** Customer accounts for staff: the list, and blocking an account (which logs it out at once). */
final class CustomerController extends AdminController
{
    public function __construct(private readonly Customer $customers, private readonly TokenService $tokens)
    {
    }

    /** GET /v1/admin/customers?q=…: newest first (at most 200). */
    public function index(Request $request): Response
    {
        $q = Validator::make($request->allQuery(), ['q' => 'nullable|string|max:80'])->validate()['q'] ?? null;

        return Response::data($this->customers->adminList($q, 200));
    }

    /** PUT /v1/admin/customers/{id} {status: active|blocked} */
    public function update(Request $request): Response
    {
        $customer = $this->customers->find($this->id($request)) ?? throw HttpException::notFound('This account does not exist.');
        $status = Validator::make($request->all(), ['status' => 'required|in:' . implode(',', Customer::STATUSES)])->validate()['status'];
        $this->customers->setStatus((int) $customer['id'], $status);
        if ($status === 'blocked') {
            $this->tokens->revokeAll('customer', (int) $customer['id']);
        }

        return Response::noContent();
    }
}
