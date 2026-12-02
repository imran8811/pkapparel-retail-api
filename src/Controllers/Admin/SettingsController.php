<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Settings;
use App\Services\NewsletterService;

/**
 * The company's details, how customers contact the shop, the delivery charge (and free delivery above an amount), and
 * the newsletter's hourly email budget. Each group is saved on its own: PUT /v1/admin/settings/{group}.
 */
final class SettingsController extends AdminController
{
    private const GROUPS = ['company', 'contact', 'delivery', 'newsletter'];

    public function __construct(private readonly Settings $settings)
    {
    }

    /** GET /v1/admin/settings */
    public function index(Request $request): Response
    {
        $values = [];
        foreach (self::GROUPS as $group) {
            $values[$group] = $this->settings->get($group, []);
        }
        $values['delivery'] += ['free_over_paisa' => null];
        $values['newsletter'] += ['per_hour' => NewsletterService::DEFAULT_PER_HOUR];

        return Response::data($values);
    }

    /** PUT /v1/admin/settings/{group} */
    public function update(Request $request): Response
    {
        $group = (string) $request->param('group');
        $value = match ($group) {
            'company' => $this->company($request->all()),
            'contact' => $this->contact($request->all()),
            'delivery' => $this->delivery($request->all()),
            'newsletter' => $this->newsletter($request->all()),
            default => throw HttpException::notFound('Unknown settings group.'),
        };

        $this->settings->set($group, $value);

        return Response::data($value);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, legal_name: ?string, address: ?string, city: string, postal_code: ?string}
     */
    private function company(array $input): array
    {
        $data = Validator::make($input, [
            'name' => 'required|string|max:120',
            'legal_name' => 'nullable|string|max:160',
            'address' => 'nullable|string|max:200',
            'city' => 'required|string|max:80',
            'postal_code' => ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9][A-Za-z0-9 -]*$/'],
        ])->validate();

        return [
            'name' => $data['name'],
            'legal_name' => $data['legal_name'] ?? null,
            'address' => $data['address'] ?? null,
            'city' => $data['city'],
            'postal_code' => $data['postal_code'] ?? null,
        ];
    }

    /**
     * The delivery charge of every order (owner decision 2026-12-02: Rs 150 to start), and the amount from which
     * delivery is free (counted after a discount code; null: never), in paisa.
     *
     * @param array<string, mixed> $input
     * @return array{fee_paisa: int, free_over_paisa: ?int}
     */
    private function delivery(array $input): array
    {
        $data = Validator::make($input, [
            'fee_paisa' => 'required|int|min:0|max:10000000',
            'free_over_paisa' => 'nullable|int|min:0|max:100000000',
        ])->validate();

        return ['fee_paisa' => $data['fee_paisa'], 'free_over_paisa' => ($data['free_over_paisa'] ?? 0) > 0 ? $data['free_over_paisa'] : null];
    }

    /**
     * How many emails an hour newsletters and back-in-stock alerts may use. Keep it well below the hosting's own
     * hourly limit, which counts order emails too.
     *
     * @param array<string, mixed> $input
     * @return array{per_hour: int}
     */
    private function newsletter(array $input): array
    {
        return ['per_hour' => Validator::make($input, ['per_hour' => 'required|int|min:1|max:10000'])->validate()['per_hour']];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{phone: string, whatsapp: ?string, email: string}
     */
    private function contact(array $input): array
    {
        if (is_string($input['whatsapp'] ?? null)) {
            // "+92 310-4489288" → "923104489288" (letters are kept, so they fail the format check)
            $input['whatsapp'] = preg_replace('/[\s()+\-.]+/', '', $input['whatsapp']);
        }
        $validator = Validator::make($input, [
            'phone' => 'required|phone',
            'whatsapp' => ['nullable', 'regex:/^[1-9][0-9]{7,14}$/'],
            'email' => 'required|email',
        ]);
        if (!$validator->passes()) {
            $errors = $validator->errors();
            if (isset($errors['whatsapp'])) {
                $errors['whatsapp'] = 'Use the full number with the country code, in digits, e.g. 923001234567.';
            }
            throw new ValidationException($errors);
        }
        $data = $validator->validate();

        return ['phone' => $data['phone'], 'whatsapp' => $data['whatsapp'] ?? null, 'email' => mb_strtolower($data['email'])];
    }
}
