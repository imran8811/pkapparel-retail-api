<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Order;
use App\Models\ReturnRequest;
use App\Services\OrderWorkflow;
use App\Services\Returns;
use App\Services\Reviews;

/**
 * An order's page without an account, opened with the key from its emailed links (`key` in the query, or in the body
 * of the actions): see it, cancel it until it is packed, return pieces within 7 days of delivery.
 */
final class OrderController
{
    public function __construct(
        private readonly Order $orders,
        private readonly ReturnRequest $returns,
        private readonly OrderWorkflow $workflow,
        private readonly Returns $returnService,
        private readonly Reviews $reviews,
    ) {
    }

    /** GET /v1/orders/{orderNo}?key=… */
    public function show(Request $request): Response
    {
        $order = $this->withKey($request);

        return Response::data($this->reviews->annotate($order, Order::present($order, $this->orders->items((int) $order['id']), $this->returns->forOrder((int) $order['id']))));
    }

    /** POST /v1/orders/{orderNo}/cancel {key} */
    public function cancel(Request $request): Response
    {
        $this->workflow->move((int) $this->withKey($request)['id'], 'cancelled', ['reason' => 'Cancelled by the customer'], null, true);

        return $this->show($request);
    }

    /** POST /v1/orders/{orderNo}/returns {key, items: [{id, quantity}], reason, refund_method, refund_account, refund_name} */
    public function requestReturn(Request $request): Response
    {
        $this->returnService->request((int) $this->withKey($request)['id'], $request->all());

        return $this->show($request);
    }

    /** POST /v1/orders/{orderNo}/reviews (multipart: key, product, rating, title?, body, photo1–photo3) */
    public function review(Request $request): Response
    {
        $this->reviews->create($this->withKey($request), $request->all(), $request->files());

        return $this->show($request);
    }

    /** @return array<string, mixed> */
    private function withKey(Request $request): array
    {
        $order = $this->orders->findByNo((string) $request->param('orderNo'));
        $key = (string) ($request->query('key') ?? $request->input('key', ''));
        if ($order === null || !Order::keyMatches($order, $key)) {
            throw HttpException::notFound('This order does not exist, or the link is not complete.');
        }

        return $order;
    }
}
