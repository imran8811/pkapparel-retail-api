<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Models\StockAlert;

/**
 * Reports for staff over the last N days (Pakistan dates): the sales summary, sales per day, best sellers, orders per
 * city, and the sizes running low. Cash on delivery: "ordered" is the value of the orders that were not cancelled
 * (undelivered ones included: they never paid), "delivered" the cash couriers collected; refunds are counted apart.
 */
final class Reports
{
    /** Sizes with this many pieces or fewer count as running low. */
    public const LOW_STOCK = 2;

    /** Dates as in Pakistan (UTC+5, no daylight saving). */
    private const LOCAL_DATE = "DATE(CONVERT_TZ(o.created_at, '+00:00', '+05:00'))";

    public function __construct(private readonly Database $db, private readonly StockAlert $alerts)
    {
    }

    /** @return array<string, mixed> */
    public function report(int $days): array
    {
        $since = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Karachi')))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $period = self::LOCAL_DATE . ' >= ?';

        $summary = $this->db->fetch(
            "SELECT COUNT(*) AS orders,
                SUM(o.status <> 'cancelled') AS kept,
                SUM(CASE WHEN o.status <> 'cancelled' THEN o.item_count ELSE 0 END) AS items,
                SUM(CASE WHEN o.status <> 'cancelled' THEN o.total_paisa ELSE 0 END) AS ordered_paisa,
                SUM(CASE WHEN o.status <> 'cancelled' THEN o.discount_paisa ELSE 0 END) AS discount_paisa,
                SUM(o.status = 'delivered') AS delivered,
                SUM(CASE WHEN o.status = 'delivered' THEN o.total_paisa ELSE 0 END) AS delivered_paisa,
                SUM(o.status = 'cancelled') AS cancelled,
                SUM(o.status = 'undelivered') AS undelivered
             FROM orders o WHERE {$period}",
            [$since],
        ) ?? [];
        $refunds = $this->db->fetch(
            "SELECT COUNT(*) AS refunds, COALESCE(SUM(r.refund_paisa), 0) AS refunded_paisa FROM returns r
             WHERE r.status = 'refunded' AND DATE(CONVERT_TZ(r.refunded_at, '+00:00', '+05:00')) >= ?",
            [$since],
        ) ?? [];
        $kept = (int) ($summary['kept'] ?? 0);
        $ordered = (int) ($summary['ordered_paisa'] ?? 0);

        $byDay = $this->db->fetchAll(
            'SELECT ' . self::LOCAL_DATE . " AS day, COUNT(*) AS orders, SUM(o.item_count) AS items, SUM(o.total_paisa) AS total_paisa
             FROM orders o WHERE {$period} AND o.status <> 'cancelled' GROUP BY day ORDER BY day DESC",
            [$since],
        );
        $bestSellers = $this->db->fetchAll(
            "SELECT i.product_slug, i.product_name, SUM(i.quantity) AS pieces, SUM(i.line_paisa) AS total_paisa
             FROM order_items i JOIN orders o ON o.id = i.order_id
             WHERE {$period} AND o.status <> 'cancelled' GROUP BY i.product_slug, i.product_name ORDER BY pieces DESC, total_paisa DESC LIMIT 10",
            [$since],
        );
        $byCity = $this->db->fetchAll(
            "SELECT o.city, COUNT(*) AS orders, SUM(o.total_paisa) AS total_paisa
             FROM orders o WHERE {$period} AND o.status <> 'cancelled' GROUP BY o.city ORDER BY orders DESC, total_paisa DESC LIMIT 10",
            [$since],
        );
        $lowStock = $this->db->fetchAll(
            "SELECT p.id AS product_id, p.name AS product_name, c.name AS color, v.size, v.stock
             FROM variants v JOIN product_colors c ON c.id = v.color_id JOIN products p ON p.id = v.product_id
             WHERE p.status = 'active' AND c.is_active = 1 AND v.stock <= ? ORDER BY v.stock, p.name, c.sort_order, v.id LIMIT 100",
            [self::LOW_STOCK],
        );

        return [
            'days' => $days,
            'since' => $since,
            'summary' => [
                'orders' => (int) ($summary['orders'] ?? 0),
                'items' => (int) ($summary['items'] ?? 0),
                'ordered_paisa' => $ordered,
                // In whole rupees, like every amount the shop shows.
                'average_paisa' => $kept > 0 ? (int) round($ordered / $kept / 100) * 100 : 0,
                'discount_paisa' => (int) ($summary['discount_paisa'] ?? 0),
                'delivered' => (int) ($summary['delivered'] ?? 0),
                'delivered_paisa' => (int) ($summary['delivered_paisa'] ?? 0),
                'cancelled' => (int) ($summary['cancelled'] ?? 0),
                'undelivered' => (int) ($summary['undelivered'] ?? 0),
                'refunds' => (int) ($refunds['refunds'] ?? 0),
                'refunded_paisa' => (int) ($refunds['refunded_paisa'] ?? 0),
            ],
            'by_day' => array_map(static fn (array $row): array => [
                'day' => (string) $row['day'], 'orders' => (int) $row['orders'], 'items' => (int) $row['items'], 'total_paisa' => (int) $row['total_paisa'],
            ], $byDay),
            'best_sellers' => array_map(static fn (array $row): array => [
                'slug' => (string) $row['product_slug'], 'name' => (string) $row['product_name'], 'pieces' => (int) $row['pieces'], 'total_paisa' => (int) $row['total_paisa'],
            ], $bestSellers),
            'by_city' => array_map(static fn (array $row): array => [
                'city' => (string) $row['city'], 'orders' => (int) $row['orders'], 'total_paisa' => (int) $row['total_paisa'],
            ], $byCity),
            // The sold-out sizes most customers asked to be told about (today, not just this period).
            'waiting' => $this->alerts->mostWanted(20),
            'low_stock' => array_map(static fn (array $row): array => [
                'product_id' => (int) $row['product_id'], 'product_name' => (string) $row['product_name'], 'color' => (string) $row['color'], 'size' => (string) $row['size'], 'stock' => (int) $row['stock'],
            ], $lowStock),
        ];
    }
}
