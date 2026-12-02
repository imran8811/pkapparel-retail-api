<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\Catalog;

/** The shop for the website: its departments and categories, product lists and product pages. */
final class ShopController
{
    public function __construct(private readonly Catalog $catalog)
    {
    }

    /** GET /v1/shop/sections: the departments, each with its categories that have products, for menus and pages. */
    public function sections(Request $request): Response
    {
        return Response::data($this->catalog->sections());
    }

    /** GET /v1/products?department=men&category=jeans-pants&q=&limit=8: product cards, newest first. */
    public function products(Request $request): Response
    {
        $query = Validator::make($request->allQuery(), [
            'department' => 'nullable|string|max:30',
            'category' => 'nullable|string|max:40',
            'q' => 'nullable|string|max:80',
            'limit' => 'nullable|int|min:1|max:' . Catalog::MAX_LIST,
        ])->validate();

        return Response::data($this->catalog->listing($query, $query['limit'] ?? Catalog::MAX_LIST));
    }

    /** GET /v1/products/{slug} */
    public function product(Request $request): Response
    {
        $product = $this->catalog->product((string) $request->param('slug'));
        if ($product === null) {
            throw HttpException::notFound('This product does not exist.');
        }

        return Response::data($product);
    }
}
