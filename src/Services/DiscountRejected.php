<?php

declare(strict_types=1);

namespace App\Services;

/** A discount code that cannot be used for this order, with the reason for the customer. */
final class DiscountRejected extends \RuntimeException
{
}
