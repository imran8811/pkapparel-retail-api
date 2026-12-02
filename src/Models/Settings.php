<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use JsonException;

/** Key/value settings stored as JSON, one row per group (company, contact…). */
final class Settings
{
    public function __construct(private readonly Database $db)
    {
    }

    public function get(string $name, mixed $default = null): mixed
    {
        $value = $this->db->fetchValue('SELECT value FROM settings WHERE name = ?', [$name]);

        return $value === null ? $default : self::decode((string) $value);
    }

    public function set(string $name, mixed $value): void
    {
        $this->db->execute(
            'INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [$name, json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
        );
    }

    private static function decode(string $json): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }
}
