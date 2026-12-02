<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\Newsletter;
use App\Models\NewsletterSubscriber;
use App\Models\Settings;

/**
 * The newsletter (owner decision 2026-12-02: written and sent from the admin, from the shop's address, in hourly
 * batches). Signing up sends a confirmation link first (double opt-in); every newsletter has an unsubscribe link and
 * the List-Unsubscribe headers mail apps use for their own unsubscribe button.
 */
final class NewsletterService
{
    /** A new confirmation email goes out at most this often per address. */
    private const CONFIRM_EVERY_MINUTES = 10;

    /** Emails an hour when staff did not set it (Admin → Newsletter); the hosting's limit also counts order emails. */
    public const DEFAULT_PER_HOUR = 100;

    public function __construct(
        private readonly NewsletterSubscriber $subscribers,
        private readonly Newsletter $newsletters,
        private readonly Mailer $mailer,
        private readonly Settings $settings,
        private readonly Config $config,
    ) {
    }

    /**
     * Sends the confirmation link to a new (or unconfirmed, or unsubscribed) address. Nothing happens for an address
     * that is subscribed, so the answer never tells who subscribed.
     */
    public function subscribe(string $email): void
    {
        $subscriber = $this->subscribers->findByEmail($email) ?? $this->subscribers->create($email);
        if ($subscriber['status'] === 'subscribed') {
            return;
        }
        $recent = $subscriber['confirm_sent_at'] !== null
            && strtotime($subscriber['confirm_sent_at'] . ' UTC') > time() - self::CONFIRM_EVERY_MINUTES * 60;
        if ($recent) {
            return;
        }
        $this->subscribers->update((int) $subscriber['id'], ['status' => 'pending', 'confirm_sent_at' => gmdate('Y-m-d H:i:s')]);
        $this->mailer->send((string) $subscriber['email'], 'Confirm your subscription | PK Apparel', $this->mailer->render('message', $this->layout() + [
            'heading' => 'Please confirm your subscription',
            'paragraphs' => [
                "You asked to receive PK Apparel's newsletter: new arrivals, sales and offers.",
                'Please confirm with the button below. If you did not ask for it, ignore this email and nothing happens.',
            ],
            'button' => 'Confirm my subscription',
            'link' => $this->webUrl('/newsletter/confirm?token=' . $subscriber['token']),
            'preheader' => 'One click to confirm your subscription.',
        ]));
    }

    /** @return string "confirmed", or "invalid" for an unknown link or one of an address that unsubscribed since */
    public function confirm(string $token): string
    {
        $subscriber = $this->subscribers->findByToken($token);
        if ($subscriber === null || $subscriber['status'] === 'unsubscribed') {
            return 'invalid';
        }
        if ($subscriber['status'] === 'pending') {
            $this->subscribers->update((int) $subscriber['id'], ['status' => 'subscribed', 'confirmed_at' => gmdate('Y-m-d H:i:s')]);
        }

        return 'confirmed';
    }

    /** @return bool false for an unknown link */
    public function unsubscribe(string $token): bool
    {
        $subscriber = $this->subscribers->findByToken($token);
        if ($subscriber === null) {
            return false;
        }
        if ($subscriber['status'] !== 'unsubscribed') {
            $this->subscribers->update((int) $subscriber['id'], ['status' => 'unsubscribed', 'unsubscribed_at' => gmdate('Y-m-d H:i:s')]);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $input {subject, body, button_label?, button_url?}
     * @return array{subject: string, body: string, button_label: ?string, button_url: ?string}
     */
    public static function validated(array $input): array
    {
        $data = Validator::make($input, [
            'subject' => 'required|string|min:3|max:150',
            'body' => 'required|string|min:10|max:10000',
            'button_label' => 'nullable|string|max:60',
            'button_url' => 'nullable|string|max:255',
        ])->validate();
        $label = trim((string) ($data['button_label'] ?? '')) ?: null;
        $url = trim((string) ($data['button_url'] ?? '')) ?: null;
        if (($label === null) !== ($url === null)) {
            throw new ValidationException([$label === null ? 'button_label' : 'button_url' => 'A button needs both its text and its link.']);
        }
        if ($url !== null && preg_match('#^(/[^\s]*|https://[^\s]+)$#', $url) !== 1) {
            throw new ValidationException(['button_url' => 'Use a page of the shop, e.g. /men/jeans-pants, or an address starting with https://']);
        }

        return ['subject' => trim($data['subject']), 'body' => trim($data['body']), 'button_label' => $label, 'button_url' => $url];
    }

    /** Sends a draft to one address (a staff member checking it), marked as a test. */
    public function sendTest(int $newsletterId, string $email): bool
    {
        $newsletter = $this->newsletters->find($newsletterId) ?? throw HttpException::notFound('This newsletter does not exist.');
        [$subject, $html] = $this->render($newsletter, null);

        return $this->mailer->send($email, "[Test] {$subject}", $html);
    }

    /**
     * Queues a draft for every subscribed address; the cron job sends it in hourly batches.
     *
     * @return int how many addresses it goes to
     */
    public function queue(int $newsletterId): int
    {
        $newsletter = $this->newsletters->find($newsletterId) ?? throw HttpException::notFound('This newsletter does not exist.');
        if ($newsletter['status'] !== 'draft') {
            throw new HttpException(409, 'already_sent', 'This newsletter was sent already.');
        }
        $count = $this->newsletters->queue($newsletterId);
        $this->newsletters->update($newsletterId, ['status' => $count > 0 ? 'sending' : 'sent', 'queued_at' => gmdate('Y-m-d H:i:s')] + ($count > 0 ? [] : ['finished_at' => gmdate('Y-m-d H:i:s')]));

        return $count;
    }

    /**
     * Sends one queued newsletter to one subscriber, with their own unsubscribe link and headers.
     *
     * @param array<string, mixed> $delivery Newsletter::pendingDeliveries() row
     */
    public function deliver(array $delivery): bool
    {
        $newsletter = $this->newsletters->find((int) $delivery['newsletter_id']);
        if ($newsletter === null) {
            return false;
        }
        [$subject, $html] = $this->render($newsletter, (string) $delivery['token']);

        return $this->mailer->send((string) $delivery['email'], $subject, $html, $this->shopEmail(), [], [
            // Mail apps show their own "unsubscribe" button: one click posts to this address (the website's).
            'List-Unsubscribe' => '<' . $this->webUrl('/newsletter/unsubscribe/one-click?token=' . $delivery['token']) . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            'Precedence' => 'bulk',
        ]);
    }

    /** Emails an hour that newsletters and back-in-stock alerts may use (Admin → Newsletter). */
    public function perHour(): int
    {
        $settings = $this->settings->get('newsletter', []);
        $perHour = is_array($settings) ? (int) ($settings['per_hour'] ?? self::DEFAULT_PER_HOUR) : self::DEFAULT_PER_HOUR;

        return max(1, $perHour);
    }

    /**
     * @param array<string, mixed> $newsletter
     * @return array{0: string, 1: string} subject and HTML; without a token (a test), the unsubscribe link is a placeholder
     */
    private function render(array $newsletter, ?string $token): array
    {
        $paragraphs = array_values(array_filter(array_map('trim', preg_split('/\R{2,}/', (string) $newsletter['body']) ?: [])));
        $link = $newsletter['button_url'] === null ? null : (str_starts_with((string) $newsletter['button_url'], '/') ? $this->webUrl((string) $newsletter['button_url']) : (string) $newsletter['button_url']);

        return [(string) $newsletter['subject'], $this->mailer->render('message', $this->layout() + [
            'heading' => (string) $newsletter['subject'],
            'paragraphs' => $paragraphs,
            'button' => $newsletter['button_label'],
            'link' => $link,
            'preheader' => mb_substr($paragraphs[0] ?? '', 0, 120),
            'unsubscribe' => $this->webUrl('/newsletter/unsubscribe?token=' . ($token ?? 'test')),
        ])];
    }

    /** @return array<string, mixed> */
    private function layout(): array
    {
        return ['contact' => $this->settings->get('contact', []), 'shop_url' => $this->webUrl('/')];
    }

    private function shopEmail(): ?string
    {
        $contact = $this->settings->get('contact', []);
        $email = is_array($contact) ? (string) ($contact['email'] ?? '') : '';

        return $email === '' ? null : $email;
    }

    private function webUrl(string $path): string
    {
        return rtrim($this->config->string('web.url'), '/') . $path;
    }
}
