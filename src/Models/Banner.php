<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

/** The home page's banners, in staff order (lowest position first). */
final class Banner
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(bool $activeOnly): array
    {
        return array_map([self::class, 'present'], $this->db->fetchAll(
            'SELECT * FROM banners' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, id',
        ));
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->db->fetch('SELECT * FROM banners WHERE id = ?', [$id]);

        return $row === null ? null : self::present($row);
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): int
    {
        return $this->db->insert('banners', $data);
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        $this->db->update('banners', $data, ['id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM banners WHERE id = ?', [$id]);
    }

    public function nextPosition(): int
    {
        return (int) $this->db->fetchValue('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM banners');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'image' => ['path' => (string) $row['image_path'], 'width' => (int) $row['image_width'], 'height' => (int) $row['image_height']],
            'title' => (string) $row['title'],
            'text' => $row['text'],
            'button_label' => $row['button_label'],
            'link' => $row['link'],
            'position' => (int) $row['sort_order'],
            'is_active' => (int) $row['is_active'] === 1,
            'updated_at' => gmdate(DATE_ATOM, (int) strtotime($row['updated_at'] . ' UTC')),
        ];
    }
}
