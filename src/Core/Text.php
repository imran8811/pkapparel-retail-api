<?php

declare(strict_types=1);

namespace App\Core;

/** Small text helpers. */
final class Text
{
    /** "Men's Slim Jeans – Blue" → "men-s-slim-jeans-blue" */
    public static function slug(string $text, int $maxLength = 190): string
    {
        if (function_exists('transliterator_transliterate')) {
            $text = (string) transliterator_transliterate('Any-Latin; Latin-ASCII', $text);
        }
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');

        return rtrim(substr($slug, 0, $maxLength), '-');
    }
}
