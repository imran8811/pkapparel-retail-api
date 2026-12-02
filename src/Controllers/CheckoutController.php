<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Account\AddressController;
use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\CustomerAddress;
use App\Services\OrderService;

/**
 * POST /v1/checkout: places the cart as an order, cash on delivery (IdentifyBuyer: a customer or a guest).
 * A customer chooses a saved address (`address_id`) or enters one, which can be saved (`save_address`); the order
 * email goes to their account's address. A guest enters the address and an email address.
 * The answer carries the order's number and the key of its page (for the website's redirect).
 */
final class CheckoutController
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly CustomerAddress $addresses,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function place(Request $request): Response
    {
        $customer = $request->attribute('customer');
        $customerId = is_array($customer) ? (int) $customer['id'] : null;
        $input = $request->all();
        $extra = Validator::make($input, [
            'address_id' => 'nullable|int|min:1',
            'email' => 'nullable|email',
            'note' => 'nullable|string|max:500',
            'save_address' => 'nullable|bool',
        ])->validate();

        if ($customerId !== null && isset($extra['address_id'])) {
            $address = $this->addresses->find($customerId, $extra['address_id']) ?? throw new ValidationException(['address_id' => 'Choose one of your addresses.']);
        } else {
            $address = AddressController::validated($input);
        }
        $email = $customerId !== null ? (string) $customer['email'] : ($extra['email'] ?? throw new ValidationException(['email' => 'Enter your email address: your order confirmation goes there.']));

        $bucket = 'checkout:' . $request->clientIp();
        if ($this->limiter->hit($bucket, 10, 3600)) {
            throw HttpException::tooManyRequests($this->limiter->retryAfter($bucket, 3600));
        }

        $placed = $this->orders->place($customerId, is_string($request->attribute('cart_token')) ? $request->attribute('cart_token') : null, [
            'name' => (string) $address['name'],
            'email' => mb_strtolower($email),
            'phone' => (string) $address['phone'],
            'line1' => (string) $address['line1'],
            'line2' => $address['line2'] ?? null,
            'city' => (string) $address['city'],
            'postal_code' => $address['postal_code'] ?? null,
            'note' => $extra['note'] ?? null,
        ]);

        // A new address joins the address book when asked, while it has room.
        if ($customerId !== null && !isset($extra['address_id']) && ($extra['save_address'] ?? false)
            && $this->addresses->count($customerId) < CustomerAddress::MAX_PER_CUSTOMER) {
            $this->addresses->create($customerId, $address, false);
        }

        return Response::data(['order_no' => $placed['order_no'], 'key' => $placed['key']], [], 201);
    }
}
