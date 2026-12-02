<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Services\NewsletterService;

/** Signing up for the newsletter (with a confirmation email), confirming, and unsubscribing. */
final class NewsletterController
{
    public function __construct(private readonly NewsletterService $newsletter, private readonly RateLimiter $limiter)
    {
    }

    /** POST /v1/newsletter {email}: the same answer whether or not the address was subscribed (5 an hour per visitor). */
    public function subscribe(Request $request): Response
    {
        $email = Validator::make($request->all(), ['email' => 'required|email'])->validate()['email'];
        $bucket = 'newsletter:' . $request->clientIp();
        if ($this->limiter->hit($bucket, 5, 3600)) {
            throw HttpException::tooManyRequests($this->limiter->retryAfter($bucket, 3600));
        }
        $this->newsletter->subscribe($email);

        return Response::data(['status' => 'check_email']);
    }

    /** POST /v1/newsletter/confirm {token} */
    public function confirm(Request $request): Response
    {
        $token = Validator::make($request->all(), ['token' => 'required|string|max:64'])->validate()['token'];

        return Response::data(['status' => $this->newsletter->confirm($token)]);
    }

    /** POST /v1/newsletter/unsubscribe {token} */
    public function unsubscribe(Request $request): Response
    {
        $token = Validator::make($request->all(), ['token' => 'required|string|max:64'])->validate()['token'];
        if (!$this->newsletter->unsubscribe($token)) {
            throw HttpException::notFound('This unsubscribe link is not valid.');
        }

        return Response::noContent();
    }
}
