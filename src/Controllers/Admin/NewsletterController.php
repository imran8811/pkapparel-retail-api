<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Models\Newsletter;
use App\Models\NewsletterSubscriber;
use App\Services\NewsletterService;

/**
 * Newsletters for staff (owner decision 2026-12-02: written and sent from the admin): the subscribers, drafts, a test
 * to oneself, and sending (in hourly batches by the cron job).
 */
final class NewsletterController extends AdminController
{
    public function __construct(
        private readonly Newsletter $newsletters,
        private readonly NewsletterSubscriber $subscribers,
        private readonly NewsletterService $service,
    ) {
    }

    /** GET /v1/admin/newsletters: the subscribers per status, the hourly budget, and every newsletter. */
    public function index(Request $request): Response
    {
        return Response::data([
            'subscribers' => $this->subscribers->countByStatus(),
            'per_hour' => $this->service->perHour(),
            'newsletters' => $this->newsletters->all(),
        ]);
    }

    /** POST /v1/admin/newsletters: a draft. */
    public function store(Request $request): Response
    {
        $id = $this->newsletters->create(NewsletterService::validated($request->all()) + ['staff_id' => $this->staff($request)['id']]);

        return Response::data(Newsletter::present((array) $this->newsletters->find($id)), [], 201);
    }

    /** PUT /v1/admin/newsletters/{id}: drafts only. */
    public function update(Request $request): Response
    {
        $id = $this->draft($request);
        $this->newsletters->update($id, NewsletterService::validated($request->all()));

        return Response::data(Newsletter::present((array) $this->newsletters->find($id)));
    }

    /** DELETE /v1/admin/newsletters/{id}: drafts only. */
    public function destroy(Request $request): Response
    {
        $this->newsletters->delete($this->draft($request));

        return Response::noContent();
    }

    /** POST /v1/admin/newsletters/{id}/test {email?}: to the staff member's own address unless another is given. */
    public function test(Request $request): Response
    {
        $email = Validator::make($request->all(), ['email' => 'nullable|email'])->validate()['email'] ?? $this->staff($request)['email'];
        if (!$this->service->sendTest($this->id($request), $email)) {
            throw new HttpException(502, 'not_sent', 'The test email could not be sent. Please check the email settings.');
        }

        return Response::data(['email' => $email]);
    }

    /** POST /v1/admin/newsletters/{id}/send: to every subscribed address, in hourly batches. */
    public function send(Request $request): Response
    {
        return Response::data(['recipients' => $this->service->queue($this->id($request))]);
    }

    private function draft(Request $request): int
    {
        $id = $this->id($request);
        $newsletter = $this->newsletters->find($id) ?? throw HttpException::notFound('This newsletter does not exist.');
        if ($newsletter['status'] !== 'draft') {
            throw new HttpException(409, 'already_sent', 'A newsletter that was sent cannot be changed.');
        }

        return $id;
    }
}
