<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\ProductColor;
use App\Models\Variant;

/**
 * A product's colours, with their photos and the stock of each size, saved together with the product from the admin's
 * product page (owner decision 2026-12-13: every variation on one page).
 *
 * The colours sent are the product's whole list, in display order: those with an id are changed, those without are
 * added, and the product's other colours are deleted (only without stock: a colour with stock can be hidden instead).
 * A colour's `pieces` ({size: number}) change its stock, all with one reason: received pieces are added, counted ones
 * set the stock, damaged ones are taken out. Each change is kept in stock_movements as before. `pieces` is not the
 * `stock` the API shows for each colour, so sending back a product as it was read never changes its stock.
 */
final class ProductVariations
{
    public const MAX_COLORS = 30;

    public function __construct(
        private readonly ProductColor $colors,
        private readonly Variant $variants,
        private readonly Stock $stock,
        private readonly ImageStore $images,
    ) {
    }

    /**
     * Checks the colours sent with a product. Problems are reported per colour, all at once: "colors.1.name",
     * "colors.0.images.2.alt", "colors.0.pieces.32"…
     *
     * @param list<array<string, mixed>> $existing the product's colours now (none for a new product)
     * @param list<string>|null $sizes the product's sizes after the save; null when they are not valid (the sizes of pieces are then not checked)
     * @return list<array{id: ?int, data: array{name: string, hex: ?string, is_active: bool}, photos: list<array<string, mixed>>, pieces: array<string, int>}>
     * @throws ValidationException
     */
    public function validate(mixed $input, array $existing, ?array $sizes): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            throw new ValidationException(['colors' => 'Must be a list of colours.']);
        }
        if (count($input) > self::MAX_COLORS) {
            throw new ValidationException(['colors' => sprintf('Add at most %d colours.', self::MAX_COLORS)]);
        }

        $known = array_flip(array_column($existing, 'id'));
        $errors = [];
        $colors = [];
        $names = [];
        $ids = [];
        foreach ($input as $index => $item) {
            $key = "colors.{$index}";
            if (!is_array($item)) {
                $errors[$key] = 'Must be a colour.';
                continue;
            }
            $id = $item['id'] ?? null;
            if ($id !== null && (!is_int($id) || !isset($known[$id]) || isset($ids[$id]))) {
                $errors["{$key}.name"] = 'This colour is no longer part of the product. Reload the page.';
                continue;
            }
            if ($id !== null) {
                $ids[$id] = true;
            }

            $check = Validator::make($item, ['name' => ProductColor::RULES['name'], 'hex' => ProductColor::RULES['hex'], 'is_active' => ProductColor::RULES['is_active']]);
            $data = null;
            if ($check->passes()) {
                $data = $check->validate();
                $name = mb_strtolower($data['name']);
                if (isset($names[$name])) {
                    $errors["{$key}.name"] = 'Another colour has this name.';
                }
                $names[$name] = true;
            } else {
                foreach ($check->errors() as $field => $message) {
                    $errors["{$key}.{$field}"] = $message;
                }
            }

            $photos = [];
            try {
                $photos = $this->images->photos($item['images'] ?? [], ProductColor::MAX_PHOTOS, "{$key}.images");
            } catch (ValidationException $e) {
                $errors += $e->fields;
            }

            $pieces = [];
            $sent = $item['pieces'] ?? [];
            if (!is_array($sent)) {
                $errors["{$key}.pieces"] = 'Must be pieces per size.';
            } else {
                foreach ($sent as $size => $value) {
                    $size = (string) $size;
                    if ($value === null || $value === '') {
                        continue;
                    }
                    if (!is_int($value) && !(is_string($value) && ctype_digit(trim($value)))) {
                        $errors["{$key}.pieces.{$size}"] = 'Enter a whole number of pieces.';
                    } elseif ((int) $value > Stock::MAX_PIECES) {
                        $errors["{$key}.pieces.{$size}"] = 'Enter a number from 0 to 100,000.';
                    } elseif ($sizes !== null && !in_array($size, $sizes, true)) {
                        $errors["{$key}.pieces.{$size}"] = "This product has no size {$size}.";
                    } else {
                        $pieces[$size] = (int) $value;
                    }
                }
            }

            if ($data !== null) {
                $colors[] = [
                    'id' => $id,
                    'data' => ['name' => $data['name'], 'hex' => isset($data['hex']) ? strtolower($data['hex']) : null, 'is_active' => $data['is_active'] ?? true],
                    'photos' => $photos,
                    'pieces' => $pieces,
                ];
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $colors;
    }

    /**
     * Saves the colours from validate(), in the caller's transaction: deletes the product's colours left out, then
     * changes the others and adds the new ones, in the order sent. The caller then makes their variants (Variant::sync).
     *
     * @param list<array<string, mixed>> $colors from validate()
     * @param list<array<string, mixed>> $existing the product's colours before the save
     * @return list<int> the colours' ids, in the order sent
     * @throws ValidationException when a colour left out still has stock
     */
    public function saveColors(int $productId, array $colors, array $existing): array
    {
        $kept = array_filter(array_column($colors, 'id'));
        $withStock = [];
        foreach ($existing as $color) {
            if (in_array($color['id'], $kept, true)) {
                continue;
            }
            $stock = $this->variants->colorStock($color['id']);
            if ($stock > 0) {
                $withStock[] = sprintf('%s has %d piece%s in stock', $color['name'], $stock, $stock === 1 ? '' : 's');
                continue;
            }
            $this->colors->delete($color['id']);
        }
        if ($withStock !== []) {
            throw new ValidationException(['colors' => implode('. ', $withStock) . '. Hide a colour with stock instead of removing it, or set its stock to 0 first.']);
        }

        // Colours that stay first, so a new colour can take a name another one just gave up.
        $ids = [];
        foreach ([false, true] as $adding) {
            foreach ($colors as $position => $color) {
                if (($color['id'] === null) !== $adding) {
                    continue;
                }
                $data = $color['data'] + [
                    'slug' => $this->colors->uniqueSlug($productId, $color['data']['name'], $color['id']),
                    'sort_order' => ($position + 1) * 10,
                ];
                if ($adding) {
                    $ids[$position] = $this->colors->create($productId, $data, $color['photos']);
                } else {
                    $this->colors->update($color['id'], $productId, $data, $color['photos']);
                    $ids[$position] = $color['id'];
                }
            }
        }
        ksort($ids);

        return array_values($ids);
    }

    /**
     * Records each colour's pieces per size, all with one reason, once the variants exist.
     *
     * @param list<array<string, mixed>> $colors from validate()
     * @param list<int> $ids the colours' ids, from saveColors()
     * @throws ValidationException e.g. "colors.0.pieces.32": "Only 2 in stock."
     */
    public function saveStock(array $colors, array $ids, string $reason, ?string $note, ?int $staffId): void
    {
        $errors = [];
        foreach ($colors as $position => $color) {
            if ($color['pieces'] === []) {
                continue;
            }
            try {
                $this->stock->apply($ids[$position], $reason, $color['pieces'], $note, $staffId);
            } catch (ValidationException $e) {
                foreach ($e->fields as $field => $message) {
                    $errors[(string) preg_replace('/^quantities\./', "colors.{$position}.pieces.", $field)] = $message;
                }
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }
}
