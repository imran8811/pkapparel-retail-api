<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Men, Women… A department's page is /{slug}, so a slug may not be one of the website's own addresses (RESERVED).
 * `possessive` is its name in titles: "Men's" in "Men's jeans pants".
 */
final class Department extends Section
{
    public const SLUG_MAX = 30;

    /** First parts of the website's own addresses (pages, admin, files): a department cannot have them as its slug. */
    public const RESERVED = [
        'about', 'account', 'admin', 'api', 'cart', 'checkout', 'contact', 'delivery', 'faq', 'favicon-ico', 'forgot-password', 'help',
        'login', 'logout', 'newsletter', 'orders', 'pages', 'policies', 'privacy', 'products', 'register', 'reset-password', 'returns',
        'robots-txt', 'sale', 'search', 'shipping', 'signup', 'sitemap-xml', 'terms', 'uploads', 'verify-email', 'wishlist',
    ];

    protected const TABLE = 'departments';

    protected const FILLABLE = ['slug', 'name', 'possessive', 'sort_order'];

    protected const PRODUCT_COLUMN = 'department_id';

    /** "Men" → "Men's", "Girls" → "Girls'" */
    public static function possessive(string $name): string
    {
        return str_ends_with(mb_strtolower($name), 's') && !str_ends_with(mb_strtolower($name), 'ss') ? "{$name}'" : "{$name}'s";
    }
}
