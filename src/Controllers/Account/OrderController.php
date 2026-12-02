<?php

declare(strict_types=1);

namespace App\Controllers\Account;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Models\Order;
use App\Models\ReturnRequest;
use App\Services\OrderWorkflow;
use App\Services\Returns;
use App\Services\Reviews;

/**
 * The customer's orders: those placed while logged in, and their guest orders once they confirmed the email address.
 * They can cancel an order until it is packed, and return pieces within 7 days of delivery.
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

    /** GET /v1/account/orders: newest first. */
    public function index(Request $request): Response
    {
        $customerId = (int) AuthController::customer($request)['id'];

        return Response::data(array_map(
            static fn (array $order): array => Order::summary($order) + ['image' => $order['image_path']],
            $this->orders->forCustomer($customerId),
        ));
    }

    /** GET /v1/account/orders/{orderNo} */
    public function show(Request $request): Response
    {
        $order = $this->own($request);

        return Response::data($this->reviews->annotate($order, Order::present($order, $this->orders->items((int) $order['id']), $this->returns->forOrder((int) $order['id']))));
    }

    /** POST /v1/account/orders/{orderNo}/cancel */
    public function cancel(Request $request): Response
    {
        $this->workflow->move((int) $this->own($request)['id'], 'cancelled', ['reason' => 'Cancelled by the customer'], null, true);

        return $this->show($request);
    }

    /** POST /v1/account/orders/{orderNo}/returns {items: [{id, quantity}], reason, refund_method, refund_account, refund_name} */
    public function requestReturn(Request $request): Response
    {
        $this->returnService->request((int) $this->own($request)['id'], $request->all());

        return $this->show($request);
    }

    /** POST /v1/account/orders/{orderNo}/reviews (multipart: product, rating, title?, body, photo1–photo3) */
    public function review(Request $request): Response
    {
        $this->reviews->create($this->own($request), $request->all(), $request->files());

        return $this->show($request);
    }

    /** @return array<string, mixed> */
    private function own(Request $request): array
    {
        $order = $this->orders->findByNo((string) $request->param('orderNo'));
        if ($order === null || (int) $order['customer_id'] !== (int) AuthController::customer($request)['id']) {
            throw HttpException::notFound('This order does not exist.');
        }

        return $order;
    }
}
