<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/**
 * Product reviews by buyers (owner decision 2026-12-02: buyers only, shown at once, staff can hide them), with up to 3
 * photos each.
 */
final class Review
{
    public const STATUSES = ['visible', 'hidden'];

    public const MAX_PHOTOS = 3;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $data
     * @param list<array{path: string, width: int, height: int}> $photos
     */
    public function create(array $data, array $photos): int
    {
        $id = $this->db->insert('reviews', $data);
        foreach ($photos as $index => $photo) {
            $this->db->insert('review_images', ['review_id' => $id, 'sort_order' => $index] + $photo);
        }

        return $id;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->fetch('SELECT * FROM reviews WHERE id = ?', [$id]);
    }

    public function setStatus(int $id, string $status): void
    {
        $this->db->update('reviews', ['status' => $status], ['id' => $id]);
    }

    /** @return list<string> Slugs of the products of an order that were reviewed from it. */
    public function reviewedSlugs(int $orderId): array
    {
        return array_map('strval', array_column($this->db->fetchAll(
            'SELECT p.slug FROM reviews r JOIN products p ON p.id = r.product_id WHERE r.order_id = ?',
            [$orderId],
        ), 'slug'));
    }

    public function exists(int $orderId, int $productId): bool
    {
        return $this->db->fetchValue('SELECT id FROM reviews WHERE order_id = ? AND product_id = ?', [$orderId, $productId]) !== null;
    }

    /**
     * A product's shown reviews, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forProduct(int $productId, int $limit): array
    {
        $rows = $this->db->fetchAll(
            "SELECT * FROM reviews WHERE product_id = ? AND status = 'visible' ORDER BY id DESC LIMIT " . $limit,
            [$productId],
        );

        return $this->present($rows);
    }

    /**
     * The average rating and number of shown reviews of each product.
     *
     * @param list<int> $productIds
     * @return array<int, array{average: float, count: int}>
     */
    public function ratings(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            "SELECT product_id, AVG(rating) AS average, COUNT(*) AS total FROM reviews
             WHERE status = 'visible' AND product_id IN (" . implode(', ', array_fill(0, count($productIds), '?')) . ') GROUP BY product_id',
            $productIds,
        );
        $ratings = [];
        foreach ($rows as $row) {
            $ratings[(int) $row['product_id']] = ['average' => round((float) $row['average'], 1), 'count' => (int) $row['total']];
        }

        return $ratings;
    }

    /**
     * Staff's list, newest first, with the product and the order.
     *
     * @return list<array<string, mixed>>
     */
    public function adminList(?string $status, int $limit): array
    {
        $rows = $this->db->fetchAll(
            'SELECT r.*, p.name AS product_name, p.slug AS product_slug, o.order_no FROM reviews r
             JOIN products p ON p.id = r.product_id LEFT JOIN orders o ON o.id = r.order_id'
            . ($status === null ? '' : ' WHERE r.status = ?') . ' ORDER BY r.id DESC LIMIT ' . $limit,
            $status === null ? [] : [$status],
        );

        return array_map(static fn (array $review, array $row): array => $review + [
            'status' => (string) $row['status'],
            'product' => ['name' => (string) $row['product_name'], 'slug' => (string) $row['product_slug']],
            'order_id' => $row['order_id'] === null ? null : (int) $row['order_id'],
            'order_no' => $row['order_no'],
        ], $this->present($rows), $rows);
    }

    /** @return array<string, int> Reviews per status. */
    public function countByStatus(): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS total FROM reviews GROUP BY status') as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function present(array $rows): array
    {
        $photos = [];
        if ($rows !== []) {
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
            foreach ($this->db->fetchAll(
                'SELECT review_id, path, width, height FROM review_images WHERE review_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY sort_order, id',
                $ids,
            ) as $photo) {
                $photos[(int) $photo['review_id']][] = ['path' => (string) $photo['path'], 'width' => (int) $photo['width'], 'height' => (int) $photo['height']];
            }
        }

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'author' => (string) $row['author'],
            'rating' => (int) $row['rating'],
            'title' => $row['title'],
            'body' => (string) $row['body'],
            'bought' => $row['bought'],
            'photos' => $photos[(int) $row['id']] ?? [],
            'created_at' => gmdate(DATE_ATOM, (int) strtotime($row['created_at'] . ' UTC')),
        ], $rows);
    }
}
