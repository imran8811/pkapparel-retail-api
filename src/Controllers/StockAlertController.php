<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\StockAlerts;

/**
 * POST /v1/stock-alerts {product, color, size, email}: "email me when it's back" for a sold-out size (IdentifyBuyer:
 * a logged-in customer's request is linked to their account). 20 an hour per visitor.
 */
final class StockAlertController
{
    public function __construct(private readonly StockAlerts $alerts, private readonly RateLimiter $limiter)
    {
    }

    public function store(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'product' => 'required|string|max:190',
            'color' => 'required|string|max:80',
            'size' => 'required|string|max:20',
            'email' => 'required|email',
        ])->validate();
        $bucket = 'stock-alert:' . $request->clientIp();
        if ($this->limiter->hit($bucket, 20, 3600)) {
            throw HttpException::tooManyRequests($this->limiter->retryAfter($bucket, 3600));
        }
        $customer = $request->attribute('customer');
        $this->alerts->request($data['product'], $data['color'], $data['size'], $data['email'], is_array($customer) ? (int) $customer['id'] : null);

        return Response::data(['status' => 'waiting'], [], 201);
    }
}
