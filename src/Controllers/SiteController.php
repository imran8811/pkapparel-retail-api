<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Models\Settings;
use App\Services\Discounts;

/**
 * GET /v1/site: the company's details, how customers contact the shop, and the delivery charge with free delivery
 * above an amount, for the website's header, footer and product pages.
 */
final class SiteController
{
    public function __construct(private readonly Settings $settings, private readonly Discounts $discounts)
    {
    }

    public function show(Request $request): Response
    {
        return Response::data([
            'company' => $this->settings->get('company', []),
            'contact' => $this->settings->get('contact', []),
            'delivery' => ['fee_paisa' => $this->discounts->deliveryFee(), 'free_over_paisa' => $this->discounts->freeDeliveryOver()],
        ]);
    }
}
