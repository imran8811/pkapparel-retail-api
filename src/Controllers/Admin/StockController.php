<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Product;
use App\Models\ProductColor;
use App\Models\Variant;
use App\Services\Stock;

/** A colour's stock per size, and the history of a product's stock. */
final class StockController extends AdminController
{
    public function __construct(
        private readonly Product $products,
        private readonly ProductColor $colors,
        private readonly Variant $variants,
        private readonly Stock $stock,
    ) {
    }

    /**
     * POST /v1/admin/product-colors/{id}/stock {reason: received|counted|damaged, quantities: {size: pieces}, note?}
     * Sizes left out (or empty) stay as they are.
     */
    public function update(Request $request): Response
    {
        $color = $this->colors->find($this->id($request)) ?? throw HttpException::notFound('This colour does not exist.');
        $input = $request->all();
        $data = Validator::make($input, [
            'reason' => 'required|in:' . implode(',', Stock::REASONS),
            'note' => 'nullable|string|max:255',
        ])->validate();

        $quantities = $input['quantities'] ?? null;
        if (!is_array($quantities)) {
            throw new ValidationException(['quantities' => 'Enter the pieces of at least one size.']);
        }
        $clean = [];
        foreach ($quantities as $size => $pieces) {
            if ($pieces === null || $pieces === '') {
                continue;
            }
            if (!is_int($pieces) && !(is_string($pieces) && ctype_digit(trim($pieces)))) {
                throw new ValidationException(["quantities.{$size}" => 'Enter a whole number of pieces.']);
            }
            $pieces = (int) $pieces;
            if ($pieces < 0 || $pieces > Stock::MAX_PIECES) {
                throw new ValidationException(["quantities.{$size}" => 'Enter a number from 0 to 100,000.']);
            }
            $clean[(string) $size] = $pieces;
        }
        if ($clean === []) {
            throw new ValidationException(['quantities' => 'Enter the pieces of at least one size.']);
        }

        $changed = $this->stock->update($color['id'], $data['reason'], $clean, $data['note'] ?? null, $this->staff($request)['id']);

        return Response::data([
            'changed' => $changed,
            'stock' => $this->variants->stockByColor([$color['id']])[$color['id']] ?? [],
        ]);
    }

    /** GET /v1/admin/products/{id}/stock-movements: the latest 50 changes, newest first. */
    public function history(Request $request): Response
    {
        $product = $this->products->find($this->id($request)) ?? throw HttpException::notFound('This product does not exist.');

        return Response::data($this->stock->history($product['id']));
    }
}
