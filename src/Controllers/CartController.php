<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\CartService;
use App\Services\Stock;

/**
 * The cart, for guests and customers (IdentifyBuyer). A guest's first item starts a cart; its token comes back once,
 * in `meta.cart_token`, for the website's cart cookie.
 */
final class CartController
{
    public function __construct(private readonly CartService $carts, private readonly RateLimiter $limiter)
    {
    }

    /** GET /v1/cart */
    public function show(Request $request): Response
    {
        return Response::data($this->carts->view(self::customerId($request), self::guestToken($request)));
    }

    /** POST /v1/cart/items {product, color, size, quantity?}: product and colour by their slugs. */
    public function add(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'product' => 'required|string|max:190',
            'color' => 'required|string|max:80',
            'size' => 'required|string|max:20',
            'quantity' => 'nullable|int|min:1|max:' . Stock::MAX_PIECES,
        ])->validate();

        $result = $this->carts->add(self::customerId($request), self::guestToken($request), $data['product'], $data['color'], $data['size'], $data['quantity'] ?? 1);

        return Response::data($result['cart'], $result['token'] === null ? [] : ['cart_token' => $result['token']]);
    }

    /** PUT /v1/cart/items/{id} {quantity} */
    public function update(Request $request): Response
    {
        $data = Validator::make($request->all(), ['quantity' => 'required|int|min:1|max:' . Stock::MAX_PIECES])->validate();

        return Response::data($this->carts->update(self::customerId($request), self::guestToken($request), (int) $request->param('id'), $data['quantity']));
    }

    /** DELETE /v1/cart/items/{id} */
    public function remove(Request $request): Response
    {
        return Response::data($this->carts->remove(self::customerId($request), self::guestToken($request), (int) $request->param('id')));
    }

    /** PUT /v1/cart/discount {code}: keeps a discount code with the cart once it applies (20 tries an hour per visitor). */
    public function applyCode(Request $request): Response
    {
        $code = Validator::make($request->all(), ['code' => 'required|string|max:30'])->validate()['code'];
        $bucket = 'discount:' . $request->clientIp();
        if ($this->limiter->hit($bucket, 20, 3600)) {
            throw HttpException::tooManyRequests($this->limiter->retryAfter($bucket, 3600));
        }

        return Response::data($this->carts->applyCode(self::customerId($request), self::guestToken($request), $code));
    }

    /** DELETE /v1/cart/discount */
    public function removeCode(Request $request): Response
    {
        return Response::data($this->carts->removeCode(self::customerId($request), self::guestToken($request)));
    }

    private static function customerId(Request $request): ?int
    {
        $customer = $request->attribute('customer');

        return is_array($customer) ? (int) $customer['id'] : null;
    }

    private static function guestToken(Request $request): ?string
    {
        $token = $request->attribute('cart_token');

        return is_string($token) ? $token : null;
    }
}
