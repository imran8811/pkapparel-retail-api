<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\Order;
use App\Models\ReturnRequest;
use App\Services\OrderWorkflow;

/** Orders for staff: the list, an order with its history and returns, its next steps and notes. */
final class OrderController extends AdminController
{
    private const LIST_LIMIT = 200;

    private const STEPS = ['packed', 'shipped', 'delivered', 'undelivered', 'cancelled'];

    public function __construct(
        private readonly Order $orders,
        private readonly ReturnRequest $returns,
        private readonly OrderWorkflow $workflow,
    ) {
    }

    /** GET /v1/admin/orders?status=placed&q=…: newest first (at most 200). */
    public function index(Request $request): Response
    {
        $filters = Validator::make($request->allQuery(), [
            'status' => 'nullable|in:' . implode(',', Order::STATUSES),
            'q' => 'nullable|string|max:80',
        ])->validate();

        $items = array_map(static fn (array $order): array => ['id' => (int) $order['id']] + Order::summary($order) + [
            'name' => (string) $order['name'],
            'phone' => (string) $order['phone'],
            'guest' => $order['customer_id'] === null,
        ], $this->orders->adminList($filters['status'] ?? null, $filters['q'] ?? null, self::LIST_LIMIT));

        return Response::data($items, ['counts' => $this->orders->countByStatus(), 'limit' => self::LIST_LIMIT]);
    }

    /** GET /v1/admin/orders/{id}: with its history (events) and returns. */
    public function show(Request $request): Response
    {
        $order = $this->orders->find($this->id($request)) ?? throw HttpException::notFound('This order does not exist.');
        $id = (int) $order['id'];

        return Response::data(['id' => $id, 'customer_id' => $order['customer_id'] === null ? null : (int) $order['customer_id']]
            + Order::present($order, $this->orders->items($id), $this->returns->forOrder($id))
            + ['events' => $this->orders->events($id)]);
    }

    /** POST /v1/admin/orders/{id}/steps {step: packed|shipped|delivered|undelivered|cancelled, courier?, tracking_no?, reason?} */
    public function step(Request $request): Response
    {
        $data = Validator::make($request->all(), [
            'step' => 'required|in:' . implode(',', self::STEPS),
            'courier' => 'nullable|string|max:60',
            'tracking_no' => 'nullable|string|max:60',
            'reason' => 'nullable|string|max:255',
        ])->validate();
        $this->workflow->move($this->id($request), $data['step'], $data, $this->staff($request)['id']);

        return $this->show($request);
    }

    /** POST /v1/admin/orders/{id}/notes {note}: in the order's history, for staff only. */
    public function note(Request $request): Response
    {
        $data = Validator::make($request->all(), ['note' => 'required|string|max:500'])->validate();
        $this->workflow->note($this->id($request), $data['note'], $this->staff($request)['id']);

        return $this->show($request);
    }
}
