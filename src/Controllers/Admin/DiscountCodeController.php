<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\DiscountCode;

/** Discount codes for staff: the list with their uses, adding, changing, and deleting one no order used. */
final class DiscountCodeController extends AdminController
{
    public function __construct(private readonly DiscountCode $codes)
    {
    }

    /** GET /v1/admin/discount-codes */
    public function index(Request $request): Response
    {
        return Response::data($this->codes->all());
    }

    /** POST /v1/admin/discount-codes */
    public function store(Request $request): Response
    {
        $id = $this->codes->create($this->validated($request->all(), null));

        return Response::data($this->codes->find($id), [], 201);
    }

    /** PUT /v1/admin/discount-codes/{id} */
    public function update(Request $request): Response
    {
        $id = $this->id($request);
        $this->codes->find($id) ?? throw HttpException::notFound('This code does not exist.');
        $this->codes->update($id, $this->validated($request->all(), $id));

        return Response::data($this->codes->find($id));
    }

    /** DELETE /v1/admin/discount-codes/{id}: only a code no order used (otherwise switch it off). */
    public function destroy(Request $request): Response
    {
        $id = $this->id($request);
        $this->codes->find($id) ?? throw HttpException::notFound('This code does not exist.');
        if ($this->codes->hasOrders($id)) {
            throw new HttpException(409, 'has_orders', 'Orders used this code, so it is kept for their history. Switch it off instead.');
        }
        $this->codes->delete($id);

        return Response::noContent();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function validated(array $input, ?int $id): array
    {
        if (is_string($input['code'] ?? null)) {
            $input['code'] = DiscountCode::normalise($input['code']);
        }
        $data = Validator::make($input, [
            'code' => ['required', 'string', 'regex:/^[A-Z0-9-]{3,30}$/'],
            'kind' => 'required|in:' . implode(',', DiscountCode::KINDS),
            'value' => 'nullable|int|min:0|max:100000000',
            'min_subtotal_paisa' => 'nullable|int|min:0|max:100000000',
            'starts_on' => 'nullable|date',
            'ends_on' => 'nullable|date',
            'max_uses' => 'nullable|int|min:1|max:1000000',
            'once_per_customer' => 'nullable|bool',
            'applies_to_sale' => 'nullable|bool',
            'is_active' => 'nullable|bool',
            'note' => 'nullable|string|max:200',
        ])->validate();

        if ($this->codes->codeTaken($data['code'], $id)) {
            throw new ValidationException(['code' => 'Another code is called this already.']);
        }
        $value = (int) ($data['value'] ?? 0);
        if ($data['kind'] === 'percent' && ($value < 1 || $value > 90)) {
            throw new ValidationException(['value' => 'Enter a percentage from 1 to 90.']);
        }
        if ($data['kind'] === 'amount' && $value < 100) {
            throw new ValidationException(['value' => 'Enter the amount it takes off, at least Rs 1.']);
        }
        if (isset($data['starts_on'], $data['ends_on']) && $data['ends_on'] < $data['starts_on']) {
            throw new ValidationException(['ends_on' => 'The last day comes after the first.']);
        }

        return [
            'code' => $data['code'],
            'kind' => $data['kind'],
            'value' => $data['kind'] === 'free_delivery' ? 0 : $value,
            'min_subtotal_paisa' => ($data['min_subtotal_paisa'] ?? 0) > 0 ? $data['min_subtotal_paisa'] : null,
            'starts_on' => $data['starts_on'] ?? null,
            'ends_on' => $data['ends_on'] ?? null,
            'max_uses' => $data['max_uses'] ?? null,
            'once_per_customer' => ($data['once_per_customer'] ?? false) ? 1 : 0,
            'applies_to_sale' => ($data['applies_to_sale'] ?? false) ? 1 : 0,
            'is_active' => ($data['is_active'] ?? true) ? 1 : 0,
            'note' => isset($data['note']) && trim($data['note']) !== '' ? trim($data['note']) : null,
        ];
    }
}
