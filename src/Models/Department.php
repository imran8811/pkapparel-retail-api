<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Men, Women, Boys… A department's page is /{slug}, so a slug may not be one of the website's own addresses (RESERVED).
 * `possessive` is its name in titles: "Men's" in "Men's jeans pants". `size_system`, when set, is the sizes its products
 * use by default whatever their category (Boys: length sizes); NULL leaves the sizes to the category's kind.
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

    protected const FILLABLE = ['slug', 'name', 'possessive', 'size_system', 'sort_order'];

    protected const PRODUCT_COLUMN = 'department_id';

    /**
     * Products of the department that use the given sizes although their category's kind has no such sizes: they rely
     * on the department's own sizes, so these cannot be taken away while the products have them.
     */
    public function productsRelyingOn(int $id, string $system): int
    {
        $rows = $this->db->fetchAll(
            'SELECT c.kind, COUNT(*) AS products FROM products p JOIN categories c ON c.id = p.category_id
             WHERE p.department_id = ? AND p.size_system = ? GROUP BY c.kind',
            [$id, $system],
        );
        $count = 0;
        foreach ($rows as $row) {
            if (!in_array($system, ProductTypes::sizeSystems((string) $row['kind']), true)) {
                $count += (int) $row['products'];
            }
        }

        return $count;
    }

    /** "Men" → "Men's", "Girls" → "Girls'" */
    public static function possessive(string $name): string
    {
        return str_ends_with(mb_strtolower($name), 's') && !str_ends_with(mb_strtolower($name), 'ss') ? "{$name}'" : "{$name}'s";
    }
}
