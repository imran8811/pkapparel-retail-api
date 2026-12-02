<?php

declare(strict_types=1);

namespace App\Controllers\Account;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Models\Product;
use App\Models\Wishlist;
use App\Services\Catalog;

/** The customer's wishlist (owner decision 2026-12-02: accounts only). */
final class WishlistController
{
    public function __construct(private readonly Wishlist $wishlist, private readonly Product $products, private readonly Catalog $catalog)
    {
    }

    /** GET /v1/account/wishlist: the saved products the shop shows (latest first), and every saved slug. */
    public function index(Request $request): Response
    {
        $customerId = (int) AuthController::customer($request)['id'];

        return Response::data([
            'items' => $this->catalog->cardsFor($this->wishlist->productIds($customerId)),
            'slugs' => $this->wishlist->slugs($customerId),
        ]);
    }

    /** GET /v1/account/wishlist/slugs: only the saved slugs (the hearts on the shop's pages). */
    public function slugs(Request $request): Response
    {
        return Response::data(['slugs' => $this->wishlist->slugs((int) AuthController::customer($request)['id'])]);
    }

    /** PUT /v1/account/wishlist/{slug} */
    public function add(Request $request): Response
    {
        $customerId = (int) AuthController::customer($request)['id'];
        $product = $this->products->findVisibleBySlug((string) $request->param('slug')) ?? throw HttpException::notFound('This product is not in the shop any more.');
        if ($this->wishlist->count($customerId) >= Wishlist::MAX_ITEMS) {
            throw new ValidationException(['product' => sprintf('Your wishlist is full (%d items). Remove some first.', Wishlist::MAX_ITEMS)]);
        }
        $this->wishlist->add($customerId, (int) $product['id']);

        return Response::data(['slugs' => $this->wishlist->slugs($customerId)]);
    }

    /** DELETE /v1/account/wishlist/{slug} */
    public function remove(Request $request): Response
    {
        $customerId = (int) AuthController::customer($request)['id'];
        $product = $this->products->findBySlug((string) $request->param('slug'));
        if ($product !== null) {
            $this->wishlist->remove($customerId, $product['id']);
        }

        return Response::data(['slugs' => $this->wishlist->slugs($customerId)]);
    }
}
